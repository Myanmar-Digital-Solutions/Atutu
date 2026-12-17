<?php

namespace App\Modules\Shared\Uploads;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Programmatic entry point to the central upload rules, for services and jobs
 * that need to assert an upload is acceptable without an HTTP rule array.
 */
class UploadValidator
{
    /**
     * @throws ValidationException
     */
    public function validate(UploadedFile $file, string $kind = 'media', ?int $maxKb = null): void
    {
        Validator::make(['file' => $file], ['file' => $this->rules($kind, $maxKb)])->validate();
    }

    public function isValid(UploadedFile $file, string $kind = 'media', ?int $maxKb = null): bool
    {
        return Validator::make(['file' => $file], ['file' => $this->rules($kind, $maxKb)])->passes();
    }

    /**
     * @return list<string>
     */
    private function rules(string $kind, ?int $maxKb): array
    {
        return match ($kind) {
            'image' => UploadRules::image($maxKb ?? 10240),
            'audio' => UploadRules::audio($maxKb ?? 25600),
            'document' => UploadRules::document($maxKb ?? 25600),
            'evidence' => UploadRules::evidence($maxKb ?? 8192),
            default => UploadRules::media($maxKb ?? 25600),
        };
    }
}
