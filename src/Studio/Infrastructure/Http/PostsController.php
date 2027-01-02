<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Domain\Story;
use App\Studio\Infrastructure\Selection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_MEMBER')]
final class PostsController
{
    public function __construct(private readonly StudioCaller $caller, private readonly Selection $selection)
    {
    }

    #[Route('/api/studio/posts', name: 'app_studio_posts', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $did = $this->caller->didReadingPosts($request);
        $offered = $this->selection->offered(
            $did,
            $request->query->get('day'),
            $request->query->get('days'),
            Selection::listNamed($request->query->get('list')),
        );

        return new JsonResponse([
            'fewest' => Selection::FEWEST,
            'most' => Selection::MOST,
            'stories' => array_map(self::told(...), $offered['stories']),
            'posts' => array_map(static fn (array $pair): array => [
                'uri' => $pair['post']->uri,
                'text' => $pair['post']->text,
                'at' => $pair['post']->at->format(DATE_ATOM),
                'pictures' => count($pair['post']->pictures),
                'story' => self::told($pair['story']),
            ], $offered['matched']),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    /** @return array<string, string|null> */
    private static function told(Story $story): array
    {
        return ['url' => $story->url(), 'outlet' => $story->outlet, 'headline' => $story->headline, 'day' => $story->day];
    }
}
