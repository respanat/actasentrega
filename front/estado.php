<?php

/**
 * Estado actual de un acta en JSON, para que la ficha del técnico se actualice sola
 * mientras el usuario firma con su teléfono (consulta cada pocos segundos).
 *
 * @copyright 2026 Ramiro Alfonso España Tejada
 * @license   GPL-3.0-or-later
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Actasentrega\Acta;

Session::checkLoginUser();

$acta = new Acta();
if (!$acta->getFromDB((int) ($_GET['id'] ?? 0)) || !$acta->puedeVerPropia()) {
    throw new AccessDeniedHttpException();
}

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
echo json_encode([
    'id'     => $acta->getID(),
    'estado' => $acta->fields['estado'],
    'fecha'  => $acta->fields['date_mod'] ?? null,
    // Con la doble firma, la ficha también se recarga cuando firma la primera persona
    'firmas' => count(\GlpiPlugin\Actasentrega\Firma::firmas($acta->getID())),
]);
