<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database;
use App\ServiceCantine;

Flight::set('flight.views.path', __DIR__ . '/../views');

const DATE_JOUR = '2026-03-02';

function afficherAccueil(PDO $pdo, ?string $message = null, string $type = 'succes', array $saisie = [], string $dateJour = DATE_JOUR): void
{
    Flight::render('accueil', [
        'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
        'menus' => $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll(),
        'message' => $message,
        'type' => $type,
        'saisie' => $saisie,
        'dateJour' => $dateJour,
    ]);
}

Flight::route('GET /', function () {
    afficherAccueil(Database::connexion());
});

Flight::route('POST /reserver', function () {
    $pdo = Database::connexion();
    $service = new ServiceCantine($pdo);
    $saisie = (array) Flight::request()->data->getData();
    $dateJour = trim((string) ($saisie['date_jour'] ?? DATE_JOUR));
    if ($dateJour === '') {
        $dateJour = DATE_JOUR;
    }

    try {
        $res = $service->creerReservation($saisie, $dateJour);
        $montantFmt = number_format($res['montant'], 0, '', ' ');
        afficherAccueil($pdo, "Réservation #{$res['id']} enregistrée (montant : {$montantFmt} Ar).", 'succes', [], $dateJour);
    } catch (InvalidArgumentException | RuntimeException $e) {
        afficherAccueil($pdo, $e->getMessage(), 'erreur', $saisie, $dateJour);
    }
});

Flight::route('POST /annuler/@id', function (string $id) {
    $pdo = Database::connexion();
    $service = new ServiceCantine($pdo);
    $data = (array) Flight::request()->data->getData();
    $dateAnnulation = trim((string) ($data['date_annulation'] ?? $data['date_jour'] ?? DATE_JOUR));
    if ($dateAnnulation === '') {
        $dateAnnulation = DATE_JOUR;
    }

    try {
        $res = $service->annulerReservation((int) $id, $dateAnnulation);
        $rembFmt = number_format($res['remboursement'], 0, '', ' ');
        afficherAccueil($pdo, "Réservation #{$res['id']} annulée (remboursement : {$rembFmt} Ar).", 'succes', [], $dateAnnulation);
    } catch (InvalidArgumentException | RuntimeException $e) {
        afficherAccueil($pdo, $e->getMessage(), 'erreur', [], $dateAnnulation);
    }
});

Flight::start();