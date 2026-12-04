<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\LegalDocument;
use App\Support\Suppression\RemovalReport;
use Illuminate\View\View;

class LegalController extends Controller
{
    public function terms(): View
    {
        return view('legal.document', [
            'title' => 'Termos de uso',
            'version' => config('legal.terms_version'),
            'document' => LegalDocument::fromText(config('legal.terms_of_use')),
            'relatedDocument' => ['label' => 'Política de privacidade', 'url' => route('legal.privacy')],
            'contactUrl' => route('contact.show'),
        ]);
    }

    /**
     * A política de remoção de registros, com o número agregado dos últimos 12 meses no começo da
     * página (App\Support\Suppression\RemovalReport). O texto e o número andam juntos de propósito:
     * a política diz o que removemos, e o número diz quanto disso aconteceu.
     */
    public function removals(): View
    {
        return view('legal.document', [
            'title' => 'Política de remoção de registros',
            'version' => config('legal.removal_policy_version'),
            'document' => LegalDocument::fromText(config('legal.removal_policy')),
            'relatedDocument' => ['label' => 'Termos de uso', 'url' => route('legal.terms')],
            'contactUrl' => route('contact.show', ['assunto' => 'support']),
            'report' => RemovalReport::lastTwelveMonths(),
        ]);
    }

    public function privacy(): View
    {
        return view('legal.document', [
            'title' => 'Política de privacidade',
            'version' => config('legal.privacy_version'),
            'document' => LegalDocument::fromText(config('legal.privacy_policy')),
            'relatedDocument' => ['label' => 'Termos de uso', 'url' => route('legal.terms')],
            'contactUrl' => route('contact.show', ['assunto' => 'privacy']),
        ]);
    }
}
