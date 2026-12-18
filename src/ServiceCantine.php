<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class ServiceCantine
{
    public const DATE_REF = '2026-03-02';
    public const CAPACITE_JOUR_MAX = 120;
    public const SEUIL_MAJORATION_COUVERTS = 50;
    public const TAUX_MAJORATION_PCT = 10;
    public const SEUIL_REMISE_JOURS = 3;
    public const TAUX_REMISE_PCT = 5;
    public const ARRONDI_CENTAINE = 100;

    public function __construct(private readonly PDO $pdo) {}

    public static function estDateValide(string $date): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return false;
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $dt !== false && $dt->format('Y-m-d') === $date;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    public function validerReservation(array $data): array
    {
        $erreurs = [];

        $client = trim((string) ($data['client'] ?? ''));
        $menu = trim((string) ($data['menu'] ?? ''));
        $couvertsRaw = $data['couverts'] ?? '';
        $dateDebut = trim((string) ($data['date_debut'] ?? ''));
        $dateFin = trim((string) ($data['date_fin'] ?? ''));

        if ($client === '') {
            $erreurs[] = 'Le nom du client est obligatoire.';
        }

        $stmtMenu = $this->pdo->prepare('SELECT prix FROM menus WHERE code = :code');
        $stmtMenu->execute(['code' => $menu]);
        if ($stmtMenu->fetch() === false) {
            $erreurs[] = 'Menu invalide.';
        }

        $couverts = filter_var($couvertsRaw, FILTER_VALIDATE_INT);
        if ($couverts === false || $couverts <= 0) {
            $erreurs[] = 'Le nombre de couverts doit être un entier positif.';
        }

        if (!self::estDateValide($dateDebut)) {
            $erreurs[] = 'Date de début invalide (attendu : AAAA-MM-JJ).';
        }
        if (!self::estDateValide($dateFin)) {
            $erreurs[] = 'Date de fin invalide (attendu : AAAA-MM-JJ).';
        }

        if ($erreurs === [] && $dateFin < $dateDebut) {
            $erreurs[] = 'La date de fin doit être supérieure ou égale à la date de début.';
        }

        return $erreurs;
    }

    /**
     * @return list<string> Jours en conflit (AAAA-MM-JJ)
     */
    public function verifierDisponibilite(
        string $dateDebut,
        string $dateFin,
        int $couvertsDemandes,
        int $capaciteMax = self::CAPACITE_JOUR_MAX
    ): array {
        if ($couvertsDemandes <= 0) {
            throw new InvalidArgumentException('Le nombre de couverts doit être positif.');
        }

        $courante = new DateTimeImmutable($dateDebut . ' 00:00:00');
        $fin = new DateTimeImmutable($dateFin . ' 00:00:00');

        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(couverts), 0)
             FROM reservations
             WHERE statut = :statut
               AND date_debut <= :jour
               AND date_fin >= :jour'
        );

        $joursEnConflit = [];

        while ($courante <= $fin) {
            $jour = $courante->format('Y-m-d');
            $stmt->execute([
                'statut' => 'confirmee',
                'jour' => $jour,
            ]);
            $dejaReserve = (int) $stmt->fetchColumn();

            if ($dejaReserve + $couvertsDemandes > $capaciteMax) {
                $joursEnConflit[] = $jour;
            }

            $courante = $courante->modify('+1 day');
        }

        return $joursEnConflit;
    }

    public function calculerMontant(int $prixUnitaire, int $couverts, int $nbJours): int
    {
        if ($prixUnitaire < 0 || $couverts <= 0 || $nbJours <= 0) {
            throw new InvalidArgumentException('Paramètres de calcul invalides.');
        }

        $montant = $prixUnitaire * $couverts * $nbJours;

        if ($couverts >= self::SEUIL_MAJORATION_COUVERTS) {
            $montant += intdiv($montant * self::TAUX_MAJORATION_PCT, 100);
        }

        if ($nbJours >= self::SEUIL_REMISE_JOURS) {
            $montant -= intdiv($montant * self::TAUX_REMISE_PCT, 100);
        }

        $reste = $montant % self::ARRONDI_CENTAINE;
        if ($reste !== 0) {
            $montant += self::ARRONDI_CENTAINE - $reste;
        }

        return $montant;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function creerReservation(array $data, string $dateReservation = self::DATE_REF): int
    {
        $erreurs = $this->validerReservation($data);
        if ($erreurs !== []) {
            throw new InvalidArgumentException(implode(' ', $erreurs));
        }

        $client = trim((string) $data['client']);
        $menu = trim((string) $data['menu']);
        $couverts = (int) $data['couverts'];
        $dateDebut = trim((string) $data['date_debut']);
        $dateFin = trim((string) $data['date_fin']);

        $conflits = $this->verifierDisponibilite($dateDebut, $dateFin, $couverts);
        if ($conflits !== []) {
            throw new RuntimeException('Capacité insuffisante sur : ' . implode(', ', $conflits));
        }

        $stmt = $this->pdo->prepare('SELECT prix FROM menus WHERE code = :code');
        $stmt->execute(['code' => $menu]);
        $prix = (int) $stmt->fetchColumn();

        $d1 = new DateTimeImmutable($dateDebut . ' 00:00:00');
        $d2 = new DateTimeImmutable($dateFin . ' 00:00:00');
        $nbJours = $d1->diff($d2)->days + 1;

        $montant = $this->calculerMontant($prix, $couverts, $nbJours);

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
            'date_reservation' => $dateReservation,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array{id: int, statut: string, date_annulation: string, remboursement: int}
     */
    public function annulerReservation(int $id, string $dateAnnulation = self::DATE_REF): array
    {
        if (!self::estDateValide($dateAnnulation)) {
            throw new InvalidArgumentException('Date d\'annulation invalide.');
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
                throw new RuntimeException('Réservation introuvable.');
            }
            if ($resa['statut'] === 'annulee') {
                throw new RuntimeException('Réservation déjà annulée.');
            }
            if ($dateAnnulation >= (string) $resa['date_debut']) {
                throw new RuntimeException('Réservation déjà commencée ou passée.');
            }

            $debut = new DateTimeImmutable((string) $resa['date_debut'] . ' 00:00:00');
            $annul = new DateTimeImmutable($dateAnnulation . ' 00:00:00');
            $joursAvant = (int) $annul->diff($debut)->format('%r%a');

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
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}