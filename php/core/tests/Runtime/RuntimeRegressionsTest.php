<?php

declare(strict_types=1);
use TenantTests\RuntimeRegressions;

require_once __DIR__.'/../Support/RuntimeRegressions.php';

foreach (['identities', 'extensions', 'proofs', 'profileCapabilities'] as $case) {
    it('keeps the '.$case.' regression fixed with default and decorator', function () use ($case): void {
        foreach ([false, true] as $decorated) {
            $records = RuntimeRegressions::$case($decorated);
            expect(count($records))->toBeGreaterThan(0);
        }
    });
}
