<?php

namespace App\Modules\Mindfulness\Services;

use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Mindfulness\Support\MindfulnessMedia;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Rewards\Support\EarnProgram;
use App\Modules\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Everything a Dhamma offering goes through after a user presses share.
 *
 * Mindfulness is the one library module the whole community writes to, so the
 * only gate between a submission and the reading surfaces is this review step.
 * Approval is also the moment the contributor is thanked, which is why the
 * loyalty credit lives here rather than in the admin controller.
 */
class MindfulnessContributionService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
        private readonly MindfulnessMedia $media,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.mindfulness.contributions_enabled', true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function submit(User $user, array $attributes, ?UploadedFile $cover = null): MindfulnessItem
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages([
                'type' => ['Contributions are paused right now. Please try again later.'],
            ]);
        }

        $this->guardDailyLimit($user);

        $title = trim((string) $attributes['title']);

        if (MindfulnessItem::query()
            ->where('created_by', $user->id)
            ->where('origin', MindfulnessItem::ORIGIN_COMMUNITY)
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
            ->exists()) {
            throw ValidationException::withMessages([
                'title' => ['You have already offered "'.$title.'" to the library.'],
            ]);
        }

        $autoPublish = ! config('atutu.mindfulness.require_approval', true);

        $item = MindfulnessItem::query()->create([
            ...$attributes,
            'title' => $title,
            'type' => $attributes['type'],
            'origin' => MindfulnessItem::ORIGIN_COMMUNITY,
            'slug' => MindfulnessItem::uniqueSlug($title),
            'status' => $autoPublish ? MindfulnessItem::STATUS_APPROVED : MindfulnessItem::STATUS_PENDING,
            'is_published' => $autoPublish,
            'published_at' => $autoPublish ? now() : null,
            'is_featured' => false,
            'position' => 0,
            'created_by' => $user->id,
            'cover_path' => $cover instanceof UploadedFile ? $this->media->storeCover($cover) : null,
        ]);

        if ($autoPublish) {
            $this->reward($item);

            $this->notify(
                $user,
                $item,
                'mindfulness.contribution_published',
                'Your offering is live',
                '"'.$item->title.'" is now in the Mindfulness library. Thank you for sharing Dhamma.',
            );
        } else {
            $this->notify(
                $user,
                $item,
                'mindfulness.contribution_submitted',
                'Offering sent for review',
                '"'.$item->title.'" is waiting for an Atutu editor to review it.',
            );

            $this->notifications->notifyAdmins(
                'mindfulness.contribution_pending',
                'New Mindfulness offering to review',
                $user->displayName().' offered "'.$item->title.'" ('.$item->type.').',
                ['mindfulness_item_id' => $item->id, 'slug' => $item->slug],
            );
        }

        return $item;
    }

    public function approve(MindfulnessItem $item, User $reviewer): MindfulnessItem
    {
        $this->assertReviewable($item);

        $item->forceFill([
            'status' => MindfulnessItem::STATUS_APPROVED,
            'is_published' => true,
            'published_at' => $item->published_at ?? now(),
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_note' => null,
        ])->save();

        $this->reward($item);

        $this->notify(
            $item->created_by,
            $item,
            'mindfulness.contribution_approved',
            'Your offering is published',
            '"'.$item->title.'" is now readable by everyone in Mindfulness.',
        );

        return $item->refresh();
    }

    public function reject(MindfulnessItem $item, User $reviewer, ?string $note = null): MindfulnessItem
    {
        $this->assertReviewable($item);

        $note = $note === null ? null : mb_substr(trim($note), 0, 255);

        $item->forceFill([
            'status' => MindfulnessItem::STATUS_REJECTED,
            'is_published' => false,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_note' => $note === '' ? null : $note,
        ])->save();

        $this->notify(
            $item->created_by,
            $item,
            'mindfulness.contribution_rejected',
            'Your offering was not published',
            '"'.$item->title.'" stayed in your contributions.'.($note ? ' Note: '.$note : ''),
        );

        return $item->refresh();
    }

    /**
     * A declined offering can be brought back by an editor without re-crediting
     * the contributor, since the approval that paid points never happened.
     */
    public function restore(MindfulnessItem $item, User $reviewer): MindfulnessItem
    {
        $item->forceFill([
            'status' => MindfulnessItem::STATUS_PENDING,
            'is_published' => false,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_note' => null,
        ])->save();

        return $item->refresh();
    }

    /**
     * @return array{limit: int, used: int, remaining: int}
     */
    public function quota(User $user): array
    {
        $limit = max(1, (int) config('atutu.mindfulness.daily_contribution_limit', 5));
        $used = $this->submissionsToday($user);

        return [
            'limit' => $limit,
            'used' => $used,
            'remaining' => max(0, $limit - $used),
        ];
    }

    private function reward(MindfulnessItem $item): void
    {
        $points = (int) config('atutu.mindfulness.contribution_reward_points', 25);

        if ($points <= 0
            || $item->created_by === null
            || ! EarnProgram::enabled(LoyaltyTransaction::SOURCE_MINDFULNESS_CONTRIBUTION)) {
            return;
        }

        $this->loyalty->creditWithSource(
            User::query()->findOrFail($item->created_by),
            $points,
            LoyaltyTransaction::REASON_EARNED,
            LoyaltyTransaction::SOURCE_MINDFULNESS_CONTRIBUTION,
            (int) $item->id,
            mb_substr('Shared "'.$item->title.'" with the Mindfulness library', 0, 255),
        );
    }

    private function guardDailyLimit(User $user): void
    {
        $quota = $this->quota($user);

        if ($quota['used'] >= $quota['limit']) {
            throw ValidationException::withMessages([
                'title' => ['You can offer '.$quota['limit'].' items per day. Come back tomorrow to share more.'],
            ]);
        }
    }

    private function submissionsToday(User $user): int
    {
        return MindfulnessItem::query()
            ->where('created_by', $user->id)
            ->where('origin', MindfulnessItem::ORIGIN_COMMUNITY)
            ->whereDate('created_at', today())
            ->count();
    }

    private function assertReviewable(MindfulnessItem $item): void
    {
        if (! $item->isCommunity()) {
            throw ValidationException::withMessages([
                'item' => ['Only community offerings go through this review queue.'],
            ]);
        }

        if ($item->status !== MindfulnessItem::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'item' => ['This offering has already been reviewed.'],
            ]);
        }
    }

    private function notify(
        User|int|null $user,
        MindfulnessItem $item,
        string $type,
        string $title,
        string $body,
    ): void {
        if ($user === null) {
            return;
        }

        $this->notifications->notify(
            $user,
            $type,
            $title,
            $body,
            ['mindfulness_item_id' => $item->id, 'slug' => $item->slug, 'status' => $item->status],
        );
    }
}
