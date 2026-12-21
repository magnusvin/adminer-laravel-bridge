<?php

declare(strict_types=1);

namespace AdminerBridge\AdminerBridge\Http\Controllers;

use AdminerBridge\AdminerBridge\AdminerAccessGuard;
use AdminerBridge\AdminerBridge\AdminerBridge;
use AdminerBridge\AdminerBridge\AdminerProcess;
use AdminerBridge\AdminerBridge\Http\AlreadySentResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminerController
{
    /**
     * Adminer resolves its static assets and internal links relative to a
     * trailing-slash "directory" URL. Laravel's router treats `/adminer` and
     * `/adminer/` as the same route (it trims trailing slashes before
     * matching) and its URL generator does the same when building a redirect
     * target, so the trailing slash has to be restored by hand and the
     * response built directly instead of via the `redirect()` helper.
     */
    public function __invoke(
        Request $request,
        AdminerBridge $bridge,
        AdminerAccessGuard $accessGuard,
        AdminerProcess $process,
    ): RedirectResponse|AlreadySentResponse|Response {
        if ($request->route('any') === null && ! str_ends_with($request->getPathInfo(), '/')) {
            $query = $request->getQueryString();

            return new RedirectResponse($request->getPathInfo().'/'.($query ? "?{$query}" : ''));
        }

        if ($bridge->runsInProcess()) {
            // Refuse a disallowed driver before starting a process for it;
            // the child checks again before Adminer boots.
            $accessGuard->enforceAllowedDriver();

            return $process->handle($request);
        }

        $bridge->serve();

        return new AlreadySentResponse;
    }
}
