<?php

namespace App\Domain\Stock\Exceptions;

use DomainException;

/**
 * A posting would take an internal location below zero.
 */
class InsufficientStockException extends DomainException
{
    public function __construct(
        public readonly int $itemId,
        public readonly string $locationCode,
        public readonly ?int $lotId,
        public readonly ?int $bagId,
        public readonly string $available,
        public readonly string $requested,
    ) {
        $scope = collect(['lot' => $lotId, 'bag' => $bagId])
            ->filter(fn (?int $id): bool => $id !== null)
            ->map(fn (int $id, string $kind): string => "{$kind} #{$id}")
            ->implode(', ');

        parent::__construct(
            "Insufficient stock of item #{$itemId} at {$locationCode}".($scope !== '' ? " ({$scope})" : '')
            .": available {$available}, requested {$requested}."
        );
    }
}
