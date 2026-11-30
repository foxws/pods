<?php

declare(strict_types=1);

use Domain\Applications\Enums\ProxyScript;
use Illuminate\Support\Facades\Process;

it('runs a POSIX shell script that exists and parses', function (ProxyScript $script) {
    expect($script->path())->toBeFile()
        ->and($script->contents())->toStartWith("#!/bin/sh\n")
        ->and(Process::run(['sh', '-n', $script->path()])->successful())->toBeTrue();
})->with(ProxyScript::cases());
