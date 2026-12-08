<?php

namespace App\Support;

use App\Models\Person;
use App\Models\Tenant;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * The legal documents (ADR-010, step 8), kept as Markdown in
 * resources/legal: the privacy notice each association gives its
 * volunteers, and, on Fieste SaaS only, the terms and the data processing
 * agreement (art. 28 GDPR) an association accepts.
 *
 * Off SaaS (LEGAL_SAAS unset: a self-hosted instance), whoever runs the
 * instance is the controller and signs nothing with Fieste: there are no
 * terms to accept or to show.
 */
final class Legal
{
    /**
     * The version of the terms and the DPA. Bump it when their substance
     * changes: every association accepts again.
     */
    public const TERMS_VERSION = '2027-01';

    public static function saas(): bool
    {
        return (bool) config('fieste.legal.saas');
    }

    /**
     * An organizer whose association has not accepted the current terms:
     * on SaaS, they accept before anything else.
     */
    public static function mustAccept(?Person $person): bool
    {
        return self::saas()
            && $person !== null
            && $person->isOrganizer()
            && $person->tenant?->terms_version !== self::TERMS_VERSION;
    }

    /**
     * The privacy notice of $tenant, or the generic one: who the controller
     * is and how to reach them are the association's.
     */
    public static function privacyNotice(?Tenant $tenant): string
    {
        return self::render('informativa', [
            'associazione' => $tenant?->name ?? 'l\'associazione che ti ha invitato',
            'contatto' => $tenant?->setting('privacy_contact') ?: 'i referenti dell\'associazione che ti hanno invitato',
        ]);
    }

    /**
     * A document as HTML. Placeholders like {associazione} are filled in
     * after the Markdown, escaped: an association's name is never markup.
     *
     * @param  array<string, string>  $values
     */
    public static function render(string $document, array $values = []): string
    {
        $html = Str::markdown(File::get(resource_path("legal/{$document}.md")), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        return strtr($html, collect($values)->mapWithKeys(fn (string $value, string $key) => ["{{$key}}" => e($value)])->all());
    }
}
