<?php

namespace App\Modules\Games\Services;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameSession;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The door between Atutu and somebody else's game.
 *
 * Opening a game writes a session row and hands back the maker's own address — the
 * one place a player goes, and the reason this module can never be accused of
 * re-hosting a game it did not make. The row is what a later score claim is checked
 * against, so the door is also the receipt.
 */
final class GamesPlay
{
    public function __construct(private readonly GamesCatalog $catalog) {}

    /**
     * @return array<string, mixed>
     */
    public function open(Game $game, ?User $viewer, Request $request, ?string $source = null): array
    {
        $source = $this->source($request, $source);

        // A heritage row is a page of rules, not a door. Counting a read of it as an
        // opening would put figures like "12 people playing chinlone right now" on the
        // shelf, and the number would be a lie about a lawn.
        if ($game->kind === Game::KIND_PHYSICAL) {
            return [
                'kind' => $game->kind,
                'url' => null,
                'message' => $this->physicalNote($game),
                'counted' => false,
                'plays_count' => (int) $game->plays_count,
                'playing_now' => 0,
            ];
        }

        $url = $this->addressFor($game, $source);

        if ($url === null) {
            throw ValidationException::withMessages([
                'game' => ['This game has no verified address yet, so there is nothing to open.'],
            ]);
        }

        $session = $this->record($game, $viewer, $request, $source);

        return [
            'kind' => $game->kind,
            'url' => $url,
            'opens' => 'new_tab',
            'host' => (string) parse_url($url, PHP_URL_HOST),
            'publisher' => $game->publisher,
            'attribution' => $game->attribution,
            'message' => 'This opens '.$game->name.' on the maker\'s own page. Atutu links out and stores nothing of the game.',
            'note' => $this->scoreNote($game),
            'session_id' => $session?->id,
            'counted' => $session !== null,
            'plays_count' => (int) $game->fresh()->plays_count,
            'playing_now' => $this->catalog->playingNow($game),
            'claimable' => $game->acceptsClaims() && $viewer !== null,
        ];
    }

    /**
     * One row per player per window, so a client that fires on every render cannot
     * inflate the number an operator shows a game's maker.
     */
    private function record(Game $game, ?User $viewer, Request $request, string $source): ?GameSession
    {
        $window = max(1, (int) config('atutu.games.session_window_minutes', 30));
        $since = now()->subMinutes($window);
        $ipHash = $this->ipHash($request);

        $already = GameSession::query()
            ->where('game_id', $game->id)
            ->where('created_at', '>=', $since)
            ->when($viewer !== null, fn ($query) => $query->where('user_id', $viewer->id))
            ->when($viewer === null, fn ($query) => $query->where('ip_hash', $ipHash))
            ->exists();

        if ($already) {
            return null;
        }

        $session = GameSession::query()->create([
            'game_id' => $game->id,
            'user_id' => $viewer?->id,
            'ip_hash' => $viewer === null ? $ipHash : null,
            'source' => $source,
        ]);

        $game->increment('plays_count');

        return $session;
    }

    /**
     * A Play Store or App Store address is what a phone actually wants; the web
     * address is what a browser wants. Both are stored, and the caller's device
     * decides, because sending a phone to a desktop three.js page is a broken button.
     */
    private function addressFor(Game $game, string $source): ?string
    {
        $url = match ($source) {
            GameSession::SOURCE_ANDROID => $game->android_url ?: $game->play_url,
            GameSession::SOURCE_IOS => $game->ios_url ?: $game->play_url,
            default => $game->play_url,
        };

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    private function source(Request $request, ?string $source): string
    {
        $given = strtolower(trim((string) ($source ?? $request->input('source', 'web'))));

        return in_array($given, GameSession::SOURCES, true) ? $given : GameSession::SOURCE_WEB;
    }

    private function physicalNote(Game $game): string
    {
        return $game->name.' is played off a screen, not in a browser. Its rules live on this page so you can find a game near you.';
    }

    private function scoreNote(Game $game): ?string
    {
        if (! $game->acceptsClaims()) {
            return null;
        }

        $wait = $game->minPlaySeconds() > 0
            ? ' Play for at least '.$this->minutes($game->minPlaySeconds()).' first.'
            : '';

        return 'Claim your best '.lcfirst((string) $game->bestScoreLine()).' when you are done.'.$wait
            .' A person reads every claim before it reaches the board or pays ATT.';
    }

    private function minutes(int $seconds): string
    {
        $minutes = (int) ceil($seconds / 60);

        return $minutes.' minute'.($minutes === 1 ? '' : 's');
    }

    private function ipHash(Request $request): ?string
    {
        $ip = $request->ip();

        return $ip === null ? null : hash('sha256', $ip.'|'.(string) config('app.key'));
    }
}
