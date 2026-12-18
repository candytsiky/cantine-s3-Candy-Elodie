<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

final class ServiceCantine
{
    public const DATE_REF = '2026-03-02';
    public const CAPACITE_JOUR_MAX = 120;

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
}