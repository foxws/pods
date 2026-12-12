<?php

declare(strict_types=1);

namespace Integrations\Lpod\Exceptions;

use Domain\Environments\Models\Environment;
use Integrations\Ssh\HostResult;
use RuntimeException;

class LpodException extends RuntimeException
{
    /**
     * ssh exits with 255 when it cannot connect, sign in, or trust the host key.
     */
    public static function unreachable(Environment $environment, HostResult $result): self
    {
        $error = trim($result->errorOutput) ?: 'ssh exited with code 255';

        $hint = match (true) {
            str_contains($error, 'Permission denied') => " As {$environment->user} on the host, add the public key of Pods to ~/.ssh/authorized_keys.",
            str_contains($error, 'Host key verification failed'), str_contains($error, 'HOST IDENTIFICATION HAS CHANGED') => ' The host key no longer matches the pinned one.',
            default => '',
        };

        return new self("Could not connect to {$environment->target()}: {$error}{$hint}");
    }

    /**
     * The machine Pods runs on has no ssh client, so no host was contacted at all.
     */
    public static function sshClientMissing(): self
    {
        return new self('Pods could not run ssh: no SSH client is installed where Pods runs. Install openssh-client in the Pods container.');
    }

    public static function notInstalled(Environment $environment): self
    {
        $binary = (string) config('services.pods.lpod_binary');

        return new self("{$binary} was not found for {$environment->target()}. Install lpod 4 or newer for that user, or set PODS_LPOD_BINARY.");
    }

    /**
     * Older lpod releases hand commands they don't know to podman, which rejects them.
     */
    public static function unsupportedCommand(string $command): UnsupportedCommandException
    {
        return new UnsupportedCommandException("The lpod on this host doesn't support \"lpod {$command}\" yet. Update lpod to a release that implements the whole of contract 1.");
    }

    /**
     * The pattern of lpod's refusal (4.7.0) to remove something its lpod.conf protects, such as
     * "Removing volumes is turned off: protect has volumes in ~/.config/lpod/lpod.conf.".
     */
    public const string ProtectedPattern = '/^Removing .+ is turned off: protect has .+$/m';

    /**
     * lpod refused, before touching the host, to remove something its lpod.conf protects. Its own
     * sentence says what and where, so it's the whole message.
     */
    public static function protectedOnHost(HostResult $result): self
    {
        preg_match(self::ProtectedPattern, $result->errorOutput, $matches);

        return new self(trim($matches[0] ?? $result->errorOutput));
    }

    public static function commandFailed(string $command, HostResult $result): self
    {
        $error = trim($result->errorOutput) ?: trim($result->output) ?: "exit code {$result->exitCode}";

        return new self("lpod {$command} failed: {$error}");
    }

    /**
     * The Caddyfile Pods rendered didn't pass caddy validate in the proxy's container, so it wasn't used.
     */
    public static function caddyfileInvalid(string $error): self
    {
        return new self('The proxy refused its new Caddyfile: '.(trim($error) ?: 'caddy validate failed').'.');
    }

    /**
     * The sites Pods wrote didn't pass caddy validate in the proxy's container, so it put back the ones it had.
     */
    public static function sitesInvalid(string $error): self
    {
        return new self('The proxy refused the new routes, so it keeps the ones it had: '.(trim($error) ?: 'caddy validate failed').'.');
    }

    /**
     * caddy reload failed in the proxy's container, so it still serves what it loaded before.
     */
    public static function proxyNotReloaded(string $error): self
    {
        return new self('The proxy couldn\'t reload: '.(trim($error) ?: 'caddy reload failed').'.');
    }

    /**
     * The application has no container from that Quadlet on the host, so there's nothing to run a command in.
     */
    public static function containerMissing(string $application, string $quadlet): self
    {
        return new self("{$application} has no container from {$quadlet}.container on the host.");
    }

    public static function catalogTimedOut(string $repository, int $seconds): self
    {
        return new self("{$repository} didn't answer within {$seconds} seconds. Reload the page to try again.");
    }

    /**
     * Every catalog repository failed, often for the same reason, such as a host that is down.
     *
     * @param  list<string>  $failures
     */
    public static function catalogUnavailable(array $failures): self
    {
        return new self(implode(' · ', array_unique($failures)));
    }

    public static function invalidJson(string $command): self
    {
        return new self("lpod {$command} did not return valid JSON. Is lpod 4 or newer installed on the host?");
    }
}
