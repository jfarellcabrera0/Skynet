<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\User;
use App\Services\Devices\DevicePairingService;
use App\Support\TerminalQr;
use Illuminate\Console\Command;

/**
 * Shows a one-time pairing QR code for the Android apps.
 */
class DevicePair extends Command
{
    protected $signature = 'device:pair
        {name=Android : A name to recognise the phone by}
        {--lab : Also allow the test lab (direct tool runs)}
        {--light : Draw the QR code for a terminal with a light background}
        {--ttl= : Minutes the code stays valid (default MOBILE_PAIRING_TTL_MINUTES)}';

    protected $description = 'Pair a phone with Skynet: shows a one-time QR code for the Android apps';

    public function handle(DevicePairingService $pairing): int
    {
        $user = User::query()->first();
        if ($user === null) {
            $this->error('No owner user yet. Connect Google at /connect or create the user first.');

            return self::FAILURE;
        }

        $scopes = [Device::SCOPE_CHAT];
        if ($this->option('lab')) {
            $scopes[] = Device::SCOPE_LAB;
        }

        $ttl = $this->option('ttl');
        $code = $pairing->start(
            $user,
            (string) $this->argument('name'),
            $scopes,
            is_numeric($ttl) ? max(1, (int) $ttl) : null,
        );

        if (! DevicePairingService::usesPublicUrl()) {
            $this->warn('MOBILE_PUBLIC_URL is empty, so the phone is pointed at APP_URL ('.$code->baseUrl.'), which it usually can\'t reach.');
            $this->warn('Expose /mobile over Tailscale and set MOBILE_PUBLIC_URL (see README, "Android apps").');
        }

        $this->newLine();
        $this->line(TerminalQr::render($code->uri(), darkTerminal: ! $this->option('light')));
        $this->newLine();
        $this->line('Scan it in the Skynet app, or paste this link: <info>'.$code->uri().'</info>');
        $this->line('Scopes: '.implode(', ', $scopes).'. Valid until '.$code->expiresAt->setTimezone((string) config('app.assistant_timezone'))->format('H:i').', once.');

        return self::SUCCESS;
    }
}
