<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one player's game state looks like on the server, so it follows the
 * player to every device:
 *  - storage: the game's localStorage (key => value), handed to the page when
 *    it loads and saved again when the game changes it.
 *  - cookies: the game's document.cookie jar (name => {v, e}).
 *  - version: goes up on every save.
 *
 * @property int $user_id
 * @property int $game_id
 * @property array $cookies map of name => {v: value, e: expiry ms|null}
 * @property array $storage map of key => string value
 * @property int $version
 */
class GamePlayerState extends Model
{
    protected $table = 'cyo_game_player_states';

    protected $fillable = ['user_id', 'game_id', 'cookies', 'storage', 'version'];

    protected $casts = [
        'cookies' => 'encrypted:array',
        'storage' => 'encrypted:array',
        'version' => 'integer',
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }
}
