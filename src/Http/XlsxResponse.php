<?php

declare(strict_types=1);

namespace App\Http;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Un classeur Excel en téléchargement, écrit pendant l'envoi, sans fichier temporaire. */
final class XlsxResponse
{
    public static function of(Spreadsheet $spreadsheet, string $filename): StreamedResponse
    {
        $response = new StreamedResponse(static function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
        });

        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename));
        // Réponse dynamique et authentifiée : jamais mise en cache par un proxy.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
