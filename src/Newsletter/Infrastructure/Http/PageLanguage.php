<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Http;

use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\InvalidEdition;
use Symfony\Component\HttpFoundation\Request;

/**
 * The language a newsletter page answers in.
 *
 * A sign-up says it by the edition it asks for; a confirm or unsubscribe page
 * is opened from a link in a letter, which carries ?lang=. Anything else, or
 * anything unrecognised, is French: that is what every address published
 * before this parameter existed means.
 */
final class PageLanguage
{
    public const DEFAULT = 'fr';

    /** @var list<string> */
    private const SPOKEN = ['fr', 'en'];

    public static function ofLink(Request $request): string
    {
        $asked = (string) $request->query->get('lang', '');

        return in_array($asked, self::SPOKEN, true) ? $asked : self::DEFAULT;
    }

    public static function ofSubmittedEdition(Request $request): string
    {
        $asked = $request->request->all()['edition'] ?? null;

        try {
            $editions = Edition::listFromForm($asked);
        } catch (InvalidEdition) {
            return self::DEFAULT;
        }

        return $editions === [] ? self::DEFAULT : $editions[0]->language();
    }
}
