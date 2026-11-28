<?php

declare(strict_types=1);

namespace Mo7mud\LaravelPaymentGateway\Services;

use Closure;
use InvalidArgumentException;
use Mo7mud\LaravelPaymentGateway\Contracts\PaymentGatewayInterface;
use Mo7mud\LaravelPaymentGateway\Enums\GatewayName;
use Throwable;

/**
 * Resolves gateways lazily, so a gateway that is registered but not configured
 * cannot break the others.
 *
 * Accepted definitions:
 *  - ['kashier' => KashierGateway::class, ...] keyed class names (preferred, fully lazy)
 *  - [KashierGateway::class, ...] a list of class names (resolved on first lookup)
 *  - [$gatewayInstance, ...] ready instances (tests)
 */
final class GatewayManager
{
    /** @var array<string, PaymentGatewayInterface> ready instances, shared by every scope */
    private array $fixed = [];

    /** @var array<string, array<string, PaymentGatewayInterface>> scope => key => gateway */
    private array $resolved = [];

    /** @var array<string, class-string|Closure> keyed definitions */
    private array $keyed = [];

    /** @var array<int, class-string|Closure> unkeyed definitions */
    private array $unkeyed = [];

    /** @var array<int, string> unkeyed definition index => the gateway key it builds */
    private array $unkeyedNames = [];

    /** @var array<string, string> definition => last resolution error */
    private array $errors = [];

    /** @var Closure(string): PaymentGatewayInterface */
    private Closure $resolver;

    /** @var (Closure(string): string)|null */
    private ?Closure $scope;

    /**
     * @param  iterable<int|string, PaymentGatewayInterface|class-string|Closure>  $gateways
     * @param  (Closure(string): PaymentGatewayInterface)|null  $resolver
     * @param  (Closure(string): string)|null  $scope  gateway key => the scope its instance is cached for
     *                                                 (the owner and its credentials), so each owner gets
     *                                                 a gateway built with its own keys
     */
    public function __construct(iterable $gateways, ?Closure $resolver = null, ?Closure $scope = null)
    {
        $this->resolver = $resolver ?? static fn (string $class): PaymentGatewayInterface => new $class;
        $this->scope = $scope;

        foreach ($gateways as $key => $gateway) {
            if ($gateway instanceof PaymentGatewayInterface) {
                $this->fixed[self::keyOf($gateway->name())] = $gateway;

                continue;
            }

            if (is_string($key)) {
                $this->keyed[strtolower($key)] = $gateway;
            } else {
                $this->unkeyed[] = $gateway;
            }
        }
    }

    public static function keyOf(GatewayName|string $name): string
    {
        return GatewayName::keyOf($name);
    }

    public function gateway(GatewayName|string $name): PaymentGatewayInterface
    {
        $key = self::keyOf($name);

        if (isset($this->fixed[$key])) {
            return $this->fixed[$key];
        }

        $scope = $this->scope !== null ? ($this->scope)($key) : '';

        if (isset($this->resolved[$scope][$key])) {
            return $this->resolved[$scope][$key];
        }

        if (isset($this->keyed[$key])) {
            return $this->resolved[$scope][$key] = $this->build($this->keyed[$key]);
        }

        foreach ($this->unkeyed as $index => $definition) {
            if (isset($this->unkeyedNames[$index]) && $this->unkeyedNames[$index] !== $key) {
                continue;
            }

            try {
                $gateway = $this->build($definition);
            } catch (Throwable $e) {
                $this->errors[is_string($definition) ? $definition : 'closure#'.$index] = $e->getMessage();

                continue;
            }

            $built = self::keyOf($gateway->name());
            $this->unkeyedNames[$index] = $built;
            $this->resolved[$scope][$built] = $gateway;

            if ($built === $key) {
                return $gateway;
            }
        }

        $message = sprintf('Payment gateway [%s] is not registered.', $key);
        if ($this->errors !== []) {
            $message .= ' Some gateways failed to load: '.implode('; ', array_map(
                static fn (string $definition, string $error): string => $definition.': '.$error,
                array_keys($this->errors),
                $this->errors,
            ));
        }

        throw new InvalidArgumentException($message);
    }

    public function has(GatewayName|string $name): bool
    {
        $key = self::keyOf($name);

        if (isset($this->fixed[$key]) || isset($this->keyed[$key]) || in_array($key, $this->unkeyedNames, true)) {
            return true;
        }

        foreach ($this->resolved as $gateways) {
            if (isset($gateways[$key])) {
                return true;
            }
        }

        return false;
    }

    /** Drops the built gateways, so the next lookup reads the credentials again. */
    public function forget(): void
    {
        $this->resolved = [];
    }

    private function build(string|Closure $definition): PaymentGatewayInterface
    {
        $gateway = $definition instanceof Closure ? $definition() : ($this->resolver)($definition);

        if (! $gateway instanceof PaymentGatewayInterface) {
            throw new InvalidArgumentException('Gateway definition does not resolve to a PaymentGatewayInterface.');
        }

        return $gateway;
    }
}
