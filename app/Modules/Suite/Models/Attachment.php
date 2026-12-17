<?php

namespace App\Modules\Suite\Models;

use App\Modules\Shared\Uploads\UploadRules;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file the workspace uploaded, hanging off a record it describes.
 *
 * The path never leaves this row unaccompanied: a download goes through the
 * endpoint that re-runs the tenant check and the app's role floor, so the URL a
 * colleague was sent cannot outlive their seat in the workspace.
 */
class Attachment extends Model
{
    public const KIND_IMAGE = 'image';

    public const KIND_AUDIO = 'audio';

    public const KIND_DOCUMENT = 'document';

    public const KIND_MEDIA = 'media';

    public const KINDS = [self::KIND_IMAGE, self::KIND_AUDIO, self::KIND_DOCUMENT, self::KIND_MEDIA];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_attachments';

    protected $fillable = [
        'workspace_id',
        'subject_type',
        'subject_id',
        'disk',
        'path',
        'name',
        'kind',
        'mime',
        'size',
        'uploaded_by_member_id',
    ];

    protected $hidden = ['path', 'disk'];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'size' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'uploaded_by_member_id');
    }

    /**
     * A `.pdf` is a document, a `.mp3` is audio, and anything else is whatever
     * the upload pipeline accepted. The kind only labels the file for the screen
     * that lists it — the rule that decided whether it could be stored at all is
     * UploadRules, and this never overrides it.
     */
    public static function kindFor(?string $mime): string
    {
        return match (UploadRules::familyFor((string) $mime)) {
            'image' => self::KIND_IMAGE,
            'audio' => self::KIND_AUDIO,
            'video' => self::KIND_MEDIA,
            default => self::KIND_DOCUMENT,
        };
    }
}
