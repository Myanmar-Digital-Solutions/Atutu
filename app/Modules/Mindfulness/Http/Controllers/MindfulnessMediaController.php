<?php

namespace App\Modules\Mindfulness\Http\Controllers;

use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Mindfulness\Support\MindfulnessMedia;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Support\Facades\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MindfulnessMediaController extends Controller
{
    public function __construct(private readonly MindfulnessMedia $media) {}

    public function media(int $item): BinaryFileResponse
    {
        $model = MindfulnessItem::query()->published()->findOrFail($item);

        abort_unless($model->hasMedia() && $this->media->exists($model->media_path), 404);

        return Response::file($this->media->absolutePath($model->media_path), [
            'Content-Type' => $model->media_mime ?: 'application/octet-stream',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'public, max-age=86400',
            'Content-Disposition' => 'inline; filename="'.$model->slug.'"',
        ]);
    }

    public function cover(int $item): BinaryFileResponse
    {
        $model = MindfulnessItem::query()->published()->findOrFail($item);

        abort_unless($this->media->exists($model->cover_path), 404);

        return Response::file($this->media->absolutePath($model->cover_path), [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
