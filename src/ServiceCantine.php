<?php

declare(strict_types=1);

namespace App;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class ServiceCantine
{
    public const DATE_REF = '2026-03-02';
    public const CAPACITE_JOUR = 120;

    public function __construct(private readonly PDO $pdo) {}

    public static function estDateValide(string $date): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return false;
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $dt !== false && $dt->format('Y-m-d') === $date;
    }

    public function validerReservation(array $data, string $dateJour = self::DATE_REF): ?string
    {
        $client = trim((string) ($data['client'] ?? ''));
        $menu = trim((string) ($data['menu'] ?? ''));
        $couvertsRaw = trim((string) ($data['couverts'] ?? ''));
        $dateDebut = trim((string) ($data['date_debut'] ?? ''));
        $dateFin = trim((string) ($data['date_fin'] ?? ''));
        $dateRef = trim((string) ($data['date_jour'] ?? $dateJour));

        $longueurNom = function_exists('mb_strlen') ? mb_strlen($client, 'UTF-8') : strlen($client);
        if ($longueurNom < 1 || $longueurNom > 40) {
            return 'R1 : le nom du client doit contenir entre 1 et 40 caractères.';
        }

        if (preg_match('/^[0-9]+$/', $couvertsRaw) !== 1) {
            return 'R1 : le nombre de couverts doit être un entier entre 1 et 50.';
        }

        $couverts = (int) $couvertsRaw;
        if ($couverts < 1 || $couverts > 50) {
            return 'R1 : le nombre de couverts doit être un entier entre 1 et 50.';
        }

        $stmtMenu = $this->pdo->prepare('SELECT prix FROM menus WHERE code = :code');
        $stmtMenu->execute(['code' => $menu]);
        if ($stmtMenu->fetch() === false) {
            return 'R1 : menu inconnu.';
        }

        if (!self::estDateValide($dateDebut) || !self::estDateValide($dateFin)) {
            return 'R2 : les dates doivent être valides au format AAAA-MM-JJ.';
        }

        if ($dateFin < $dateDebut) {
            return 'R2 : la date de fin ne peut pas être avant la date de début.';
        }

        $dDebut = new DateTimeImmutable($dateDebut . ' 00:00:00');
        $dFin = new DateTimeImmutable($dateFin . ' 00:00:00');
        $nbJours = $dDebut->diff($dFin)->days + 1;

        if ($nbJours > 5) {
            return 'R2 : la durée maximale est de 5 jours.';
        }

        if (!self::estDateValide($dateRef)) {
            return 'R3 : date du jour invalide.';
        }

        $dJour = new DateTimeImmutable($dateRef . ' 00:00:00');
        $ecartDebut = (int) $dJour->diff($dDebut)->format('%r%a');

        if ($ecartDebut < 2) {
            return 'R3 : le premier jour doit être au moins 2 jours après la date du jour.';
        }

        $periode = new DatePeriod($dDebut, new DateInterval('P1D'), $dFin->modify('+1 day'));
        $stmtDispo = $this->pdo->prepare(
            'SELECT COALESCE(SUM(couverts), 0)
             FROM reservations
             WHERE statut = :statut
               AND date_debut <= :jour
               AND date_fin >= :jour'
        );

        foreach ($periode as $jour) {
            $jourStr = $jour->format('Y-m-d');
            $stmtDispo->execute([
                'statut' => 'confirmee',
                'jour' => $jourStr,
            ]);
            $dejaPris = (int) $stmtDispo->fetchColumn();

            if ($dejaPris + $couverts > self::CAPACITE_JOUR) {
                return 'R4 : capacité maximale dépassée le ' . $jourStr . '.';
            }
        }

        return null;
    }

    public function calculerMontant(int $prixUnitaire, int $couverts, int $nbJours, int $ecartDebut): int
    {
        $repas = $couverts * $nbJours;
        $montant = $prixUnitaire * $repas;

        if ($ecartDebut >= 2 && $ecartDebut <= 4) {
            $montant += intdiv($montant * 10, 100);
        }

        if ($repas >= 100) {
            $montant -= intdiv($montant * 10, 100);
        }

        return intdiv($montant + 99, 100) * 100;
    }

    public function creerReservation(array $data, string $dateReservation = self::DATE_REF): array
    {
        $dateRef = trim((string) ($data['date_jour'] ?? $dateReservation));
        $erreur = $this->validerReservation($data, $dateRef);
        if ($erreur !== null) {
            throw new InvalidArgumentException($erreur);
        }

        $client = trim((string) $data['client']);
        $menu = trim((string) $data['menu']);
        $couverts = (int) trim((string) $data['couverts']);
        $dateDebut = trim((string) $data['date_debut']);
        $dateFin = trim((string) $data['date_fin']);

        $stmt = $this->pdo->prepare('SELECT prix FROM menus WHERE code = :code');
        $stmt->execute(['code' => $menu]);
        $prix = (int) $stmt->fetchColumn();

        $dJour = new DateTimeImmutable($dateRef . ' 00:00:00');
        $dDebut = new DateTimeImmutable($dateDebut . ' 00:00:00');
        $dFin = new DateTimeImmutable($dateFin . ' 00:00:00');

        $nbJours = $dDebut->diff($dFin)->days + 1;
        $ecartDebut = (int) $dJour->diff($dDebut)->format('%r%a');
        $montant = $this->calculerMontant($prix, $couverts, $nbJours, $ecartDebut);

        $insert = $this->pdo->prepare(
            'INSERT INTO reservations
                (client, menu, couverts, date_debut, date_fin, montant, statut, date_reservation, date_annulation, remboursement)
             VALUES
                (:client, :menu, :couverts, :date_debut, :date_fin, :montant, :statut, :date_reservation, NULL, 0)'
        );
        $insert->execute([
            'client' => $client,
            'menu' => $menu,
            'couverts' => $couverts,
            'date_debut' => $dateDebut,
            'date_fin' => $dateFin,
            'montant' => $montant,
            'statut' => 'confirmee',
            'date_reservation' => $dateRef,
        ]);

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'montant' => $montant,
        ];
    }

    public function annulerReservation(int $id, string $dateAnnulation = self::DATE_REF): array
    {
        if (!self::estDateValide($dateAnnulation)) {
            throw new InvalidArgumentException('R8 : date d\'annulation invalide.');
        }

        $this->pdo->beginTransaction();

        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, date_debut, montant, statut
                 FROM reservations
                 WHERE id = :id'
            );
            $stmt->execute(['id' => $id]);
            $resa = $stmt->fetch();

            if ($resa === false) {
                throw new RuntimeException('R8 : réservation introuvable.');
            }
            if ($resa['statut'] === 'annulee') {
                throw new RuntimeException('R8 : réservation déjà annulée.');
            }

            $debut = new DateTimeImmutable((string) $resa['date_debut'] . ' 00:00:00');
            $annul = new DateTimeImmutable($dateAnnulation . ' 00:00:00');
            $joursAvant = (int) $annul->diff($debut)->format('%r%a');

            if ($joursAvant < 0) {
                throw new RuntimeException('R8 : réservation déjà commencée.');
            }

            $taux = match (true) {
                $joursAvant >= 7 => 100,
                $joursAvant >= 3 => 50,
                default => 0,
            };
            $remboursement = intdiv((int) $resa['montant'] * $taux, 100);

            $update = $this->pdo->prepare(
                'UPDATE reservations
                 SET statut = :statut,
                     date_annulation = :date_annulation,
                     remboursement = :remboursement
                 WHERE id = :id'
            );
            $update->execute([
                'statut' => 'annulee',
                'date_annulation' => $dateAnnulation,
                'remboursement' => $remboursement,
                'id' => $id,
            ]);

            $this->pdo->commit();

            return [
                'id' => $id,
                'statut' => 'annulee',
                'date_annulation' => $dateAnnulation,
                'remboursement' => $remboursement,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}