<?php

namespace App\Service\Construction;

use Symfony\Component\HttpFoundation\Response;

/** A construction use case refused the request; the status tells the controller how to answer (400, 403, 404, 409). */
final class ConstructionRefused extends \RuntimeException
{
    public function __construct(string $message, private readonly int $status = Response::HTTP_CONFLICT)
    {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self($message, Response::HTTP_BAD_REQUEST);
    }

    public static function notFound(string $message): self
    {
        return new self($message, Response::HTTP_NOT_FOUND);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, Response::HTTP_FORBIDDEN);
    }

    /**
     * Runs a domain operation and turns its rule violations into refusals: invalid input (400) or a state conflict (409).
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function guard(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (\InvalidArgumentException $exception) {
            throw self::invalid($exception->getMessage());
        } catch (\DomainException $exception) {
            throw new self($exception->getMessage());
        }
    }

    public function getStatus(): int
    {
        return $this->status;
    }
}
