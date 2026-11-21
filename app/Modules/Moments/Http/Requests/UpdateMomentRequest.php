<?php

namespace App\Modules\Moments\Http\Requests;

use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Services\MomentFriendship;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateMomentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $files = $this->file('media');

        if ($files !== null) {
            $this->files->set('media', is_array($files) ? array_values(array_filter($files)) : [$files]);
        }

        foreach (['media_width', 'media_height', 'remove_media_ids'] as $field) {
            if ($this->has($field) && ! is_array($this->input($field))) {
                $this->merge([$field => [$this->input($field)]]);
            }
        }

        foreach (['body', 'location_name'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $this->merge([$field => $value === '' ? null : $value]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKb = max(1, (int) config('atutu.moments.media_max_kb', 25600));
        $maxImages = max(1, (int) config('atutu.moments.max_images', 9));

        return [
            'body' => ['sometimes', 'nullable', 'string', 'max:'.max(1, (int) config('atutu.moments.body_max', 2000))],
            'visibility' => ['sometimes', 'required', Rule::in(Moment::VISIBILITIES)],
            'audience_user_ids' => ['sometimes', 'nullable', 'array', 'max:'.max(1, (int) config('atutu.moments.max_audience', 500))],
            'audience_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'remind_user_ids' => ['sometimes', 'nullable', 'array', 'max:'.max(1, (int) config('atutu.moments.max_reminders', 20))],
            'remind_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'mention_user_ids' => ['sometimes', 'nullable', 'array', 'max:'.max(1, (int) config('atutu.moments.max_mentions', 20))],
            'mention_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'media' => ['sometimes', 'nullable', 'array', 'max:'.$maxImages],
            'media.*' => [
                'file',
                'max:'.$maxKb,
                'mimetypes:image/jpeg,image/png,image/gif,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm',
            ],
            'media_width' => ['sometimes', 'nullable', 'array', 'max:'.$maxImages],
            'media_width.*' => ['integer', 'min:1', 'max:20000'],
            'media_height' => ['sometimes', 'nullable', 'array', 'max:'.$maxImages],
            'media_height.*' => ['integer', 'min:1', 'max:20000'],
            'remove_media_ids' => ['sometimes', 'nullable', 'array', 'max:'.$maxImages],
            'remove_media_ids.*' => ['integer', 'distinct'],
            'location_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'location_lat' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'location_lng' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $moment = $this->route('moment');

            if (! $moment instanceof Moment) {
                return;
            }

            $data = $validator->getData();
            $user = $this->user();
            $friendship = app(MomentFriendship::class);

            $visibility = $data['visibility'] ?? $moment->visibility;
            $audienceProvided = array_key_exists('audience_user_ids', $data);
            $remindersProvided = array_key_exists('remind_user_ids', $data);
            $audience = array_values(array_unique(array_map('intval', $data['audience_user_ids'] ?? [])));
            $reminders = array_values(array_unique(array_map('intval', $data['remind_user_ids'] ?? [])));
            $mentionsProvided = array_key_exists('mention_user_ids', $data);
            $mentions = array_values(array_unique(array_map('intval', $data['mention_user_ids'] ?? [])));
            $files = $this->file('media') ?? [];
            $files = is_array($files) ? array_values(array_filter($files)) : [$files];
            $removeIds = array_values(array_unique(array_map('intval', $data['remove_media_ids'] ?? [])));

            $existingMedia = $moment->media()->get(['id', 'type']);
            $removedMedia = $existingMedia->whereIn('id', $removeIds);

            if ($removedMedia->count() !== count($removeIds)) {
                $validator->errors()->add('remove_media_ids', 'One of those photos is not part of this moment.');
            }

            $remainingMedia = $existingMedia->whereNotIn('id', $removeIds);
            $finalMediaCount = $remainingMedia->count() + count($files);
            $maxImages = max(1, (int) config('atutu.moments.max_images', 9));

            if ($finalMediaCount > $maxImages) {
                $validator->errors()->add('media', 'A moment can contain at most '.$maxImages.' photos.');
            }

            $hasVideo = $remainingMedia->contains(fn ($media) => $media->type === 'video');

            foreach ($files as $file) {
                $mime = $file?->getMimeType() ?: $file?->getClientMimeType();

                if (is_string($mime) && str_starts_with($mime, 'video')) {
                    $hasVideo = true;
                    break;
                }
            }

            if ($hasVideo && $finalMediaCount > 1) {
                $validator->errors()->add('media', 'A moment can contain one video or up to nine photos, not both.');
            }

            $finalBody = array_key_exists('body', $data) ? $data['body'] : $moment->body;

            if (($finalBody === null || trim((string) $finalBody) === '') && $finalMediaCount === 0) {
                $validator->errors()->add('body', 'Add a caption or a photo/video.');
            }

            $finalAudience = $audienceProvided
                ? $audience
                : $moment->audience()->pluck('users.id')->map(fn ($id) => (int) $id)->all();

            $audienceVisibility = in_array($visibility, [Moment::VISIBILITY_PARTIAL, Moment::VISIBILITY_EXCLUDE], true);

            if ($audienceVisibility && $finalAudience === []) {
                $validator->errors()->add('audience_user_ids', 'Select at least one friend for this audience.');
            }

            if ($audienceProvided && ! $audienceVisibility && $audience !== []) {
                $validator->errors()->add('audience_user_ids', 'Audience selection is only used for partial or excluded visibility.');
            }

            foreach ($audience as $id) {
                $target = User::query()->find($id);

                if ($target === null || ! $friendship->areFriends($user, $target)) {
                    $validator->errors()->add('audience_user_ids', 'Moments can only be shared with friends.');
                    break;
                }
            }

            if ($visibility === Moment::VISIBILITY_PRIVATE && $remindersProvided && $reminders !== []) {
                $validator->errors()->add('remind_user_ids', 'Private moments cannot remind friends.');
            }

            foreach ($reminders as $id) {
                if ($id === $user->id) {
                    $validator->errors()->add('remind_user_ids', 'You cannot remind yourself.');
                    continue;
                }

                $target = User::query()->find($id);

                if ($target === null || ! $friendship->areFriends($user, $target)) {
                    $validator->errors()->add('remind_user_ids', 'You can only remind friends.');
                    continue;
                }

                if (! $this->audienceCanSee($visibility, $finalAudience, $target->id)) {
                    $validator->errors()->add('remind_user_ids', 'A reminded friend must be able to see this moment.');
                }
            }

            if ($visibility === Moment::VISIBILITY_PRIVATE && $mentionsProvided && $mentions !== []) {
                $validator->errors()->add('mention_user_ids', 'Private moments cannot mention friends.');
            }

            foreach ($mentions as $id) {
                if ($id === $user->id) {
                    $validator->errors()->add('mention_user_ids', 'You cannot mention yourself.');
                    continue;
                }

                $target = User::query()->find($id);

                if ($target === null || ! $friendship->areFriends($user, $target)) {
                    $validator->errors()->add('mention_user_ids', 'You can only mention friends.');
                    continue;
                }

                if (! $this->audienceCanSee($visibility, $finalAudience, $target->id)) {
                    $validator->errors()->add('mention_user_ids', 'A mentioned friend must be able to see this moment.');
                }
            }
        }];
    }

    /**
     * @param  list<int>  $audience
     */
    private function audienceCanSee(string $visibility, array $audience, int $userId): bool
    {
        return match ($visibility) {
            Moment::VISIBILITY_PRIVATE => false,
            Moment::VISIBILITY_PARTIAL => in_array($userId, $audience, true),
            Moment::VISIBILITY_EXCLUDE => ! in_array($userId, $audience, true),
            default => true,
        };
    }
}
