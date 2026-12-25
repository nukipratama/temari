<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\LegalDocuments;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class LegalController extends Controller
{
    public function terms(): Response
    {
        return self::render(LegalDocuments::terms());
    }

    public function privacy(): Response
    {
        return self::render(LegalDocuments::privacy());
    }

    public function trainingDisclaimer(): Response
    {
        return self::render(LegalDocuments::trainingDisclaimer());
    }

    /**
     * @param  array{slug: string, title: string, updated: string, intro: string, summary: list<string>, sections: list<array{id?: string, heading: string, paragraphs: list<string>}>}  $document
     */
    private static function render(array $document): Response
    {
        return Inertia::render('Legal/Document', [
            ...$document,
            'updated' => mb_strtolower(Carbon::parse($document['updated'])->format('j M Y')),
        ]);
    }
}
