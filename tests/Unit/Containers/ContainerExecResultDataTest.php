<?php

declare(strict_types=1);

use Domain\Containers\DataObjects\ContainerExecResultData;

it('gives the output without terminal escape sequences, and keeps the raw output', function (): void {
    $result = new ContainerExecResultData(
        exit_code: 0,
        stdout: "\e[32mUser has been created.\e[39m\n\e]8;;https://example.com\e\\docs\e]8;;\e\\\n",
        stderr: "\e[1;31mFailed\e[0m \e[2K\e[1Gdone\n",
    );

    expect($result->plainStdout())->toBe("User has been created.\ndocs\n")
        ->and($result->plainStderr())->toBe("Failed done\n")
        ->and($result->stdout)->toContain("\e[32m");
});
