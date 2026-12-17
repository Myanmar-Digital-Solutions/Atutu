<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Contracts;

interface Source
{
    /**
     * The site key this resolver answers for, as it is stored on a link and as
     * the admin toggles see it: direct, youtube, tiktok, facebook, x, instagram.
     */
    public function resolver(): string;

    public function displayName(): string;

    /**
     * Whether a member may ask this resolver anything at all right now. A
     * disabled source refuses before it touches the network, so the queue does
     * not fill with jobs that will fail for a switch nobody mentioned.
     */
    public function enabled(): bool;

    /**
     * The host names this resolver was written for. They are public because an
     * operator switching a source on wants to know what it will start answering.
     *
     * @return list<string>
     */
    public function hosts(): array;

    /**
     * Cheap and honest: does this link belong to this site? Host match only —
     * never a request.
     */
    public function owns(string $url, string $host): bool;

    /**
     * Turn a pasted page address into something Atutu can pull bytes from.
     *
     * With no quality asked for, the answer is the ladder a card draws: every
     * tier the site really publishes, best first. With one asked for, the same
     * call picks a rendition and names the address the engine will write from —
     * which is also where a site that cannot serve what was asked says so.
     */
    public function resolve(string $url, string $quality = '', string $mode = 'file'): ResolvedLink;
}
