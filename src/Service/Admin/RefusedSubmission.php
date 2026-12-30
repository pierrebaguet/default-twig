<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BackOfficeDefaultTwigBundle\Service\Admin;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Shows the screen of a refused write again, with what was typed in its form and a 422:
 * the screen is the one the redirection would have opened, rendered in the same request.
 * A form reads what was posted to its own address with bo_refused_input().
 */
final readonly class RefusedSubmission
{
    public const ATTRIBUTE = '_bo_refused_submission';

    public function __construct(private HttpKernelInterface $kernel)
    {
    }

    /**
     * What was posted to this form address and refused, null when the screen is shown for any
     * other reason.
     *
     * @return array<string, mixed>|null
     */
    public static function inputOf(?Request $mainRequest, string $action): ?array
    {
        $refused = $mainRequest?->attributes->get(self::ATTRIBUTE);

        return \is_array($refused) && parse_url($action, \PHP_URL_PATH) === $refused['action'] ? $refused['input'] : null;
    }

    public function redisplay(Request $request, string $screenUrl): Response
    {
        // A fragment is the browser's business, it is not part of what is requested.
        $uri = explode('#', $screenUrl, 2)[0];
        $parts = parse_url($uri);
        $queryString = (string) ($parts['query'] ?? '');
        parse_str($queryString, $query);

        $server = [
            'REQUEST_METHOD' => Request::METHOD_GET,
            'REQUEST_URI' => $uri,
            'QUERY_STRING' => $queryString,
        ] + $request->server->all();
        unset($server['CONTENT_TYPE'], $server['CONTENT_LENGTH'], $server['HTTP_CONTENT_TYPE'], $server['HTTP_CONTENT_LENGTH']);

        $refused = [
            'action' => $request->getBaseUrl().$request->getPathInfo(),
            'input' => $request->request->all(),
        ];
        // The screen and its fragments read it from the request of the page, the refused one.
        $request->attributes->set(self::ATTRIBUTE, $refused);

        $screen = $request->duplicate($query, [], [], null, [], $server);
        // duplicate() keeps the attributes when it is given none.
        $screen->attributes->replace([self::ATTRIBUTE => $refused]);

        $response = $this->kernel->handle($screen, HttpKernelInterface::SUB_REQUEST);

        // A screen that cannot be shown (gone, not allowed to read it) keeps the redirection.
        if (Response::HTTP_OK !== $response->getStatusCode()) {
            return new RedirectResponse($screenUrl);
        }

        return $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
