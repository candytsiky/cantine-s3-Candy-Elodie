<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database;
use App\ServiceCantine;

Flight::set('flight.views.path', __DIR__ . '/../views');

const DATE_JOUR = '2026-03-02';

/**
 * @param array<string, mixed> $saisie
 */
function afficherAccueil(PDO $pdo, ?string $message = null, string $type = 'succes', array $saisie = []): void
{
    Flight::render('accueil', [
        'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
        'menus' => $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll(),
        'message' => $message,
        'type' => $type,
        'saisie' => $saisie,
        'dateJour' => DATE_JOUR,
    ]);
}

Flight::route('GET /', function () {
    afficherAccueil(Database::connexion());
});

Flight::route('POST /reservations', function () {
    $pdo = Database::connexion();
    $service = new ServiceCantine($pdo);
    $saisie = (array) Flight::request()->data->getData();

    try {
        $id = $service->creerReservation($saisie, DATE_JOUR);
        afficherAccueil($pdo, "Réservation #$id enregistrée.", 'succes', []);
    } catch (InvalidArgumentException | RuntimeException $e) {
        afficherAccueil($pdo, $e->getMessage(), 'erreur', $saisie);
    }
});

Flight::route('POST /annuler/@id', function (string $id) {
    $pdo = Database::connexion();
    $service = new ServiceCantine($pdo);
    $dateAnnulation = trim((string) (Flight::request()->data->date_annulation ?? DATE_JOUR));

    try {
        $res = $service->annulerReservation((int) $id, $dateAnnulation);
        $message = "Réservation #{$res['id']} annulée (remboursement : {$res['remboursement']} Ar).";
        afficherAccueil($pdo, $message, 'succes', []);
    } catch (InvalidArgumentException | RuntimeException $e) {
        afficherAccueil($pdo, $e->getMessage(), 'erreur', []);
    }
});

Flight::start();