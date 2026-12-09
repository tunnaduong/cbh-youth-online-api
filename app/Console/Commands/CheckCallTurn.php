<?php

namespace App\Console\Commands;

use App\Http\Controllers\CallController;
use Illuminate\Console\Command;

class CheckCallTurn extends Command
{
    protected $signature = 'calls:check-turn';

    protected $description = 'Show the ICE servers handed to call clients and whether a TURN relay is configured';

    public function handle(): int
    {
        $servers = app(CallController::class)->getIceServersList();
        $hasTurn = false;

        foreach ($servers as $server) {
            $urls = (array) ($server['urls'] ?? []);
            $isTurn = collect($urls)->contains(fn ($u) => str_starts_with($u, 'turn:') || str_starts_with($u, 'turns:'));
            $hasCreds = !empty($server['username']) && !empty($server['credential']);
            $hasTurn = $hasTurn || ($isTurn && $hasCreds);
            $this->line(sprintf('%s %s%s', $isTurn ? 'TURN' : 'STUN', implode(', ', $urls), $isTurn ? ($hasCreds ? ' (credentials ok)' : ' (MISSING credentials)') : ''));
        }

        if (!$hasTurn) {
            $this->error('No usable TURN server. Video calls across mobile/carrier NAT will fail. Set CLOUDFLARE_TURN_KEY_ID + CLOUDFLARE_TURN_API_TOKEN (or WEBRTC_TURN_*).');
            return self::FAILURE;
        }

        $this->info('TURN relay configured.');
        return self::SUCCESS;
    }
}
