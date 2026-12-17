<?php

namespace App\Modules\Integrations\Ai\Contracts;

/**
 * The half of the AI layer that can read a photograph.
 *
 * Not every provider answers with images, and a provider that cannot is a normal
 * configuration rather than an error — so the capability is asked for before it is
 * used. Callers that still work without a photo (a typed name, a barcode) keep
 * working when supportsVision() says no.
 */
interface AiVisionClient
{
    public function supportsVision(): bool;

    /**
     * Ask for a JSON answer about an image, passed as raw bytes and its media type.
     *
     * @return array<string, mixed>
     */
    public function generateJsonFromImage(string $prompt, string $image, string $mime): array;
}
