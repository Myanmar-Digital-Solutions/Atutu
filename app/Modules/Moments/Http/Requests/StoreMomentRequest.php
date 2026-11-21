<?php

namespace App\Modules\Moments\Http\Requests;

use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Services\MomentFriendship;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreMomentRequest extends FormRequest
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

        foreach (['media_width', 'media_height'] as $field) {
            if ($this->has($field) && ! is_array($this->input($field))) {
                $this->merge([$field => [$this->input($field)]]);
            }
        }

        if ($this->has('body') && is_string($this->input('body'))) {
            $body = trim($this->input('body'));
            $this->merge(['body' => $body === '' ? null : $body]);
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
            'body' => ['nullable', 'string', 'max:'.max(1, (int) config('atutu.moments.body_max', 2000))],
            'visibility' => ['nullable', Rule::in(Moment::VISIBILITIES)],
            'audience_user_ids' => ['nullable', 'array', 'max:'.max(1, (int) config('atutu.moments.max_audience', 500))],
            'audience_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'remind_user_ids' => ['nullable', 'array', 'max:'.max(1, (int) config('atutu.moments.max_reminders', 20))],
            'remind_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'mention_user_ids' => ['nullable', 'array', 'max:'.max(1, (int) config('atutu.moments.max_mentions', 20))],
            'mention_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'media' => ['nullable', 'array', 'max:'.$maxImages],
            'media.*' => [
                'file',
                'max:'.$maxKb,
                'mimetypes:image/jpeg,image/png,image/gif,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm',
            ],
            'media_width' => ['nullable', 'array', 'max:'.$maxImages],
            'media_width.*' => ['integer', 'min:1', 'max:20000'],
            'media_height' => ['nullable', 'array', 'max:'.$maxImages],
            'media_height.*' => ['integer', 'min:1', 'max:20000'],
            'location_name' => ['nullable', 'string', 'max:120'],
            'location_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'location_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'booking_event_id' => ['nullable', 'integer', 'exists:booking_events,id'],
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

            $data = $validator->getData();
            $visibility = $data['visibility'] ?? Moment::VISIBILITY_PUBLIC;
            $audience = array_values(array_unique(array_map('intval', $data['audience_user_ids'] ?? [])));
            $reminders = array_values(array_unique(array_map('intval', $data['remind_user_ids'] ?? [])));
            $mentions = array_values(array_unique(array_map('intval', $data['mention_user_ids'] ?? [])));
            $files = $this->file('media') ?? [];
            $files = is_array($files) ? $files : [$files];
            $user = $this->user();
            $friendship = app(MomentFriendship::class);

            $hasVideo = false;

            foreach ($files as $file) {
                $mime = $file?->getMimeType() ?: $file?->getClientMimeType();

                if (is_string($mime) && str_starts_with($mime, 'video')) {
                    $hasVideo = true;
                    break;
                }
            }

            if ($hasVideo && count($files) > 1) {
                $validator->errors()->add('media', 'A moment can contain one video or up to nine photos, not both.');
            }

            if (empty($data['body']) && $files === []) {
                $validator->errors()->add('body', 'Add a caption or a photo/video.');
            }

            $audienceVisibility = in_array($visibility, [Moment::VISIBILITY_PARTIAL, Moment::VISIBILITY_EXCLUDE], true);

            if ($audienceVisibility && $audience === []) {
                $validator->errors()->add('audience_user_ids', 'Select at least one friend for this audience.');
            }

            if (! $audienceVisibility && $audience !== []) {
                $validator->errors()->add('audience_user_ids', 'Audience selection is only used for partial or excluded visibility.');
            }

            foreach ($audience as $id) {
                $target = User::query()->find($id);

                if ($target === null || ! $friendship->areFriends($user, $target)) {
                    $validator->errors()->add('audience_user_ids', 'Moments can only be shared with friends.');
                    break;
                }
            }

            if ($visibility === Moment::VISIBILITY_PRIVATE && $reminders !== []) {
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

                if (! $this->audienceCanSee($visibility, $audience, $target->id)) {
                    $validator->errors()->add('remind_user_ids', 'A reminded friend must be able to see this moment.');
                }
            }

            if ($visibility === Moment::VISIBILITY_PRIVATE && $mentions !== []) {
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

                if (! $this->audienceCanSee($visibility, $audience, $target->id)) {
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
