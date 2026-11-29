<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Password;

/**
 * Run the password broker outside the request.
 *
 * For a registered address the broker writes a token, hashes it and sends mail;
 * for an unknown one it returns almost at once. Done inline, that difference
 * tells a caller which addresses exist even though both get the same response.
 * Queueing only the notification would leave the token write and the hash in the
 * request, so the whole call moves here.
 *
 * Not a TenantAwareJob: the caller is anonymous and there is no tenant to carry.
 */
class SendPasswordResetLinkJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public readonly string $email) {}

    public function handle(): void
    {
        Password::sendResetLink(['email' => $this->email]);
    }
}
