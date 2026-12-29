<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('refuses handles and frames that outlive their scope', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('lifetime', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
