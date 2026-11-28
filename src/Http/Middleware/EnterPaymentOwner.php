<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentOwnerContext;
use Mo7mud\LaravelPaymentGateway\Exceptions\UnknownPaymentOwnerException;
use Mo7mud\LaravelPaymentGateway\Ownership\PaymentOwnership;
use Symfony\Component\HttpFoundation\Response;

/**
 * Webhooks and returns run as the owner named in their URL, so the signature
 * is checked with that owner's key and only that owner's payments are found.
 * The payload never picks the owner. With owners.required on, a URL without
 * an owner, or with an unknown one, is a 404.
 */
final class EnterPaymentOwner
{
    public function __construct(private readonly PaymentOwnerContext $owners) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $owner = is_object($route) ? $route->parameter('owner') : null;

        if (! is_string($owner) || $owner === '') {
            if (PaymentOwnership::required()) {
                abort(404);
            }

            return $next($request);
        }

        $route->forgetParameter('owner');

        try {
            return $this->owners->run($owner, static fn (): Response => $next($request));
        } catch (UnknownPaymentOwnerException) {
            abort(404);
        }
    }
}
