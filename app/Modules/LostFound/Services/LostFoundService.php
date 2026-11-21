<?php

namespace App\Modules\LostFound\Services;

use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\LostFound\Support\LostFoundPhotoStorage;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Rewards\Support\EarnProgram;
use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LostFoundService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
        private readonly UserPrivacyService $privacy,
        private readonly LostFoundPhotoStorage $photos,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.lost_found.enabled', true);
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return [
            'enabled' => $this->enabled(),
            'currency' => $this->currency(),
            'types' => LostFoundPost::TYPES,
            'categories' => LostFoundPost::CATEGORIES,
            'statuses' => LostFoundPost::STATUSES,
            'reward' => [
                'min' => $this->rewardMin(),
                'max' => $this->rewardMax(),
            ],
            'limits' => [
                'max_open_posts' => $this->maxOpenPosts(),
                'post_ttl_days' => $this->postTtlDays(),
                'handover_days' => $this->handoverDays(),
                'photo_max_kb' => $this->photoMaxKb(),
            ],
            'points' => [
                'finder_return' => $this->finderPoints(),
                'per_1000_reward' => $this->rewardPointsPerThousand(),
            ],
            'flow' => [
                'lost' => 'The owner escrows the reward when posting. A finder claims; the owner accepts and confirms handover with the one-time code to release the money.',
                'found' => 'The finder posts the item. The owner claims and can offer a reward, which is escrowed when the finder accepts. The owner confirms handover with the one-time code.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPost(User $user, array $data, ?UploadedFile $photo = null): LostFoundPost
    {
        $this->assertEnabled();

        $open = LostFoundPost::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [LostFoundPost::STATUS_OPEN, LostFoundPost::STATUS_MATCHED])
            ->count();

        if ($open >= $this->maxOpenPosts()) {
            throw ValidationException::withMessages([
                'title' => ['You already have '.$open.' active lost and found posts. Resolve or cancel one first.'],
            ]);
        }

        // Found posts never hold money up front; the item owner offers a reward
        // from their claim so the finder does not fund their own reward.
        $reward = $data['type'] === LostFoundPost::TYPE_LOST
            ? $this->normalizeReward((int) ($data['reward_amount'] ?? 0))
            : 0;
        $photoPath = $photo === null ? null : $this->photos->store($photo, $user->id);

        try {
            return DB::transaction(function () use ($user, $data, $reward, $photoPath): LostFoundPost {
                $post = LostFoundPost::query()->create([
                    'number' => $this->number(),
                    'user_id' => $user->id,
                    'type' => (string) $data['type'],
                    'category' => (string) ($data['category'] ?? 'other'),
                    'title' => $this->clean($data['title'], 160),
                    'description' => $this->clean($data['description'], 5000),
                    'location_label' => $this->clean($data['location_label'], 200),
                    'latitude' => isset($data['latitude']) ? (float) $data['latitude'] : null,
                    'longitude' => isset($data['longitude']) ? (float) $data['longitude'] : null,
                    'occurred_at' => isset($data['occurred_at'])
                        ? Carbon::parse($data['occurred_at'])->toDateString()
                        : null,
                    'reward_amount' => $reward,
                    'reward_currency' => $this->currency(),
                    'status' => LostFoundPost::STATUS_OPEN,
                    'photo_path' => $photoPath,
                    'contact_note' => isset($data['contact_note'])
                        ? $this->clean($data['contact_note'], 255)
                        : null,
                    'expires_at' => now()->addDays($this->postTtlDays()),
                ]);

                if ($reward > 0) {
                    $this->escrowPostReward($user, $post, 'Reward held for '.$post->number);
                }

                return $post->refresh();
            });
        } catch (\Throwable $exception) {
            $this->photos->delete($photoPath);

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updatePost(
        User $user,
        LostFoundPost $post,
        array $data,
        ?UploadedFile $photo = null,
        bool $removePhoto = false,
    ): LostFoundPost {
        $this->assertEnabled();

        $newPhoto = $photo === null ? null : $this->photos->store($photo, $user->id);
        $oldPhoto = null;

        try {
            [$updated, $oldPhoto] = DB::transaction(function () use (
                $user,
                $post,
                $data,
                $newPhoto,
                $removePhoto,
            ): array {
                /** @var LostFoundPost $locked */
                $locked = LostFoundPost::query()->whereKey($post->id)->lockForUpdate()->firstOrFail();

                if ((int) $locked->user_id !== (int) $user->id) {
                    abort(404);
                }

                if (! $locked->canBeEdited()) {
                    throw ValidationException::withMessages([
                        'post' => ['Only open posts without an accepted claim can be edited.'],
                    ]);
                }

                if (array_key_exists('type', $data) && $data['type'] !== $locked->type) {
                    throw ValidationException::withMessages([
                        'type' => ['The post type cannot be changed after publishing.'],
                    ]);
                }

                $attributes = [];

                foreach (['category', 'title', 'description', 'location_label', 'contact_note'] as $field) {
                    if (! array_key_exists($field, $data)) {
                        continue;
                    }

                    $attributes[$field] = match ($field) {
                        'title' => $this->clean($data[$field], 160),
                        'description' => $this->clean($data[$field], 5000),
                        'location_label' => $this->clean($data[$field], 200),
                        'contact_note' => $this->clean($data[$field], 255),
                        default => $data[$field],
                    };
                }

                if (array_key_exists('latitude', $data) || array_key_exists('longitude', $data)) {
                    $attributes['latitude'] = $data['latitude'] ?? null;
                    $attributes['longitude'] = $data['longitude'] ?? null;
                }

                if (array_key_exists('occurred_at', $data)) {
                    $attributes['occurred_at'] = $data['occurred_at'] === null
                        ? null
                        : Carbon::parse($data['occurred_at'])->toDateString();
                }

                if (array_key_exists('reward_amount', $data) && $locked->isLost()) {
                    $newReward = $this->normalizeReward((int) $data['reward_amount']);
                    $oldReward = (int) $locked->reward_amount;

                    if ($newReward !== $oldReward) {
                        $heldReward = $locked->hasHeldReward() ? $oldReward : 0;
                        $delta = $newReward - $heldReward;

                        if ($delta > 0) {
                            $transaction = $this->wallets->debit(
                                $user,
                                $delta,
                                WalletTransaction::REASON_FOUND_LOST_REWARD_ESCROW,
                                $locked,
                                'Additional reward held for '.$locked->number,
                                ['post_type' => $locked->type, 'reward_amount' => $newReward],
                            );

                            $attributes['reward_escrow_transaction_id'] = $transaction->id;
                            $attributes['reward_escrowed_at'] = now();
                            $attributes['reward_refunded_at'] = null;
                        } elseif ($heldReward > 0) {
                            $this->wallets->credit(
                                $user,
                                abs($delta),
                                WalletTransaction::REASON_FOUND_LOST_REWARD_REFUND,
                                $locked,
                                'Reward reduced for '.$locked->number,
                                ['post_type' => $locked->type, 'reward_amount' => $newReward],
                            );

                            if ($newReward === 0) {
                                $attributes['reward_escrowed_at'] = null;
                                $attributes['reward_escrow_transaction_id'] = null;
                                $attributes['reward_refunded_at'] = now();
                            }
                        }

                        if ($newReward > 0) {
                            $attributes['reward_released_at'] = null;
                        }

                        $attributes['reward_amount'] = $newReward;
                    }
                }

                $removed = null;

                if ($newPhoto !== null) {
                    $removed = $locked->photo_path;
                    $attributes['photo_path'] = $newPhoto;
                } elseif ($removePhoto) {
                    $removed = $locked->photo_path;
                    $attributes['photo_path'] = null;
                }

                if ($attributes !== []) {
                    $locked->forceFill($attributes)->save();
                }

                return [$locked->refresh(), $removed];
            });
        } catch (\Throwable $exception) {
            $this->photos->delete($newPhoto);

            throw $exception;
        }

        if ($oldPhoto !== null && $oldPhoto !== $newPhoto) {
            $this->photos->delete($oldPhoto);
        }

        return $updated;
    }

    public function cancelPost(User $poster, LostFoundPost $post): LostFoundPost
    {
        $this->assertEnabled();

        [$fresh, $rejected] = DB::transaction(function () use ($poster, $post): array {
            /** @var LostFoundPost $locked */
            $locked = LostFoundPost::query()->whereKey($post->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->user_id !== (int) $poster->id) {
                abort(404);
            }

            if ($locked->isClosed()) {
                throw ValidationException::withMessages([
                    'post' => ['This post is already closed.'],
                ]);
            }

            if ($locked->accepted_claim_id !== null) {
                throw ValidationException::withMessages([
                    'post' => ['Cancel the accepted handover before cancelling this post.'],
                ]);
            }

            $rejected = $this->rejectPendingClaims($locked, 'The poster cancelled this ad.');

            if ($locked->hasHeldReward()) {
                $this->refundPostReward($locked, 'Reward returned for cancelled '.$locked->number);
            }

            $locked->forceFill([
                'status' => LostFoundPost::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'accepted_claim_id' => null,
            ])->save();

            return [$locked->refresh(), $rejected];
        });

        $this->notifyClaimants(
            $rejected,
            'lost_found.post_cancelled',
            'Claim closed',
            'The poster cancelled the ad, so this claim is no longer active.',
            ['post_id' => $post->id],
        );

        return $fresh;
    }

    public function showPost(LostFoundPost $post, ?User $viewer): LostFoundPost
    {
        if ($viewer === null || (int) $viewer->id !== (int) $post->user_id) {
            LostFoundPost::query()->whereKey($post->id)->increment('views_count');
            $post->views_count = (int) $post->views_count + 1;
        }

        return $post;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_before_id: int|null}
     */
    public function browse(User $viewer, array $filters): array
    {
        $limit = max(1, min(50, (int) ($filters['limit'] ?? 20)));
        $filters['viewer_id'] = $viewer->id;
        $query = $this->baseQuery($viewer);

        $status = $filters['status'] ?? null;

        if ($status === 'all') {
            // leave unfiltered
        } elseif (is_string($status) && in_array($status, LostFoundPost::STATUSES, true)) {
            $query->where('status', $status);
        } else {
            $query->whereIn('status', [LostFoundPost::STATUS_OPEN, LostFoundPost::STATUS_MATCHED]);
        }

        $this->applyFilters($query, $filters);

        $geo = $this->hasCoordinates($filters);

        if ($geo) {
            $radius = max(0.5, min(100.0, (float) ($filters['radius_km'] ?? 10)));
            $posts = $this->nearby(
                $query,
                (float) $filters['latitude'],
                (float) $filters['longitude'],
                $limit,
                $radius,
            );

            return [
                'data' => $posts
                    ->map(fn (LostFoundPost $post) => $this->presentPost($post, $viewer))
                    ->values()
                    ->all(),
                'has_more' => false,
                'next_before_id' => null,
            ];
        }

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        $posts = $query->latest('id')->limit($limit + 1)->get();
        $hasMore = $posts->count() > $limit;
        $page = $posts->take($limit);

        return [
            'data' => $page
                ->map(fn (LostFoundPost $post) => $this->presentPost($post, $viewer))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? (int) $page->last()->id : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_before_id: int|null}
     */
    public function myPosts(User $viewer, array $filters): array
    {
        $filters['mine'] = true;
        $filters['status'] = $filters['status'] ?? 'all';

        return $this->browse($viewer, $filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_before_id: int|null}
     */
    public function claimsFor(User $viewer, array $filters): array
    {
        $limit = max(1, min(50, (int) ($filters['limit'] ?? 20)));
        $role = (string) ($filters['role'] ?? 'all');

        $query = LostFoundClaim::query()
            ->with(['post.user', 'claimant'])
            ->where(function (Builder $builder) use ($viewer, $role): void {
                if ($role === 'claimant') {
                    $builder->where('claimant_id', $viewer->id);
                } elseif ($role === 'poster') {
                    $builder->whereHas('post', fn (Builder $post) => $post->where('user_id', $viewer->id));
                } else {
                    $builder->where('claimant_id', $viewer->id)
                        ->orWhereHas('post', fn (Builder $post) => $post->where('user_id', $viewer->id));
                }
            })
            ->latest('id');

        $status = $filters['status'] ?? null;

        if (is_string($status) && in_array($status, LostFoundClaim::STATUSES, true)) {
            $query->where('status', $status);
        }

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        $claims = $query->limit($limit + 1)->get();
        $hasMore = $claims->count() > $limit;
        $page = $claims->take($limit);

        return [
            'data' => $page
                ->map(fn (LostFoundClaim $claim) => $this->presentClaim($claim, $viewer))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? (int) $page->last()->id : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function submitClaim(User $claimant, LostFoundPost $post, array $data): LostFoundClaim
    {
        $this->assertEnabled();

        if ((int) $post->user_id === (int) $claimant->id) {
            throw ValidationException::withMessages([
                'post' => ['You cannot claim your own lost and found post.'],
            ]);
        }

        if (! $post->isOpen()) {
            throw ValidationException::withMessages([
                'post' => ['This post is no longer accepting claims.'],
            ]);
        }

        if ($post->isExpired()) {
            throw ValidationException::withMessages([
                'post' => ['This post has expired.'],
            ]);
        }

        if ($claimant->isBanned() || $claimant->isDeactivated()) {
            throw ValidationException::withMessages([
                'post' => ['This account cannot submit claims right now.'],
            ]);
        }

        if ($this->privacy->blockedBetween($claimant, $post->user)) {
            abort(403, 'You cannot claim this post.');
        }

        $offeredReward = $post->isFound()
            ? $this->normalizeReward((int) ($data['reward_amount'] ?? 0))
            : 0;

        [$claim, $isNew] = DB::transaction(function () use ($claimant, $post, $data, $offeredReward): array {
            /** @var LostFoundPost $lockedPost */
            $lockedPost = LostFoundPost::query()->whereKey($post->id)->lockForUpdate()->firstOrFail();

            if (! $lockedPost->isOpen()) {
                throw ValidationException::withMessages([
                    'post' => ['This post is no longer accepting claims.'],
                ]);
            }

            /** @var LostFoundClaim|null $existing */
            $existing = LostFoundClaim::query()
                ->where('post_id', $lockedPost->id)
                ->where('claimant_id', $claimant->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && in_array($existing->status, [
                LostFoundClaim::STATUS_PENDING,
                LostFoundClaim::STATUS_ACCEPTED,
                LostFoundClaim::STATUS_DISPUTED,
                LostFoundClaim::STATUS_COMPLETED,
            ], true)) {
                throw ValidationException::withMessages([
                    'post' => ['You already have an active claim for this post.'],
                ]);
            }

            $isNew = $existing === null;

            $attributes = [
                'status' => LostFoundClaim::STATUS_PENDING,
                'message' => $this->clean($data['message'], 2000),
                'proof_note' => isset($data['proof_note']) ? $this->clean($data['proof_note'], 2000) : null,
                'contact_phone' => isset($data['contact_phone']) ? $this->clean($data['contact_phone'], 30) : null,
                'reward_amount' => $offeredReward,
                'reward_currency' => $lockedPost->reward_currency,
                'reward_escrowed_at' => null,
                'reward_escrow_transaction_id' => null,
                'reward_released_at' => null,
                'payout_transaction_id' => null,
                'reward_refunded_at' => null,
                'handover_code' => null,
                'rejection_reason' => null,
                'dispute_reason' => null,
                'resolution_note' => null,
                'accepted_at' => null,
                'rejected_at' => null,
                'withdrawn_at' => null,
                'cancelled_at' => null,
                'completed_at' => null,
                'disputed_at' => null,
                'expires_at' => null,
            ];

            if ($existing === null) {
                $claim = LostFoundClaim::query()->create($attributes + [
                    'post_id' => $lockedPost->id,
                    'claimant_id' => $claimant->id,
                ]);
                $lockedPost->increment('claims_count');
            } else {
                $existing->forceFill($attributes)->save();
                $claim = $existing;
            }

            return [$claim->refresh(), $isNew];
        });

        if ($isNew) {
            $this->notifications->notify(
                $post->user,
                'lost_found.claim_received',
                'New claim on your post',
                $claimant->displayName().' responded to “'.$post->title.'”. Review the claim to arrange the handover.',
                [
                    'post_id' => $post->id,
                    'claim_id' => $claim->id,
                    'type' => $post->type,
                ],
            );
        }

        return $claim->load(['post.user', 'claimant']);
    }

    public function acceptClaim(User $poster, LostFoundClaim $claim): LostFoundClaim
    {
        $this->assertEnabled();

        [$fresh, $rejected] = DB::transaction(function () use ($poster, $claim): array {
            /** @var LostFoundPost $post */
            $post = LostFoundPost::query()->whereKey($claim->post_id)->lockForUpdate()->firstOrFail();

            if ((int) $post->user_id !== (int) $poster->id) {
                abort(404);
            }

            /** @var LostFoundClaim $locked */
            $locked = LostFoundClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->post_id !== (int) $post->id) {
                abort(404);
            }

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'claim' => ['This claim is no longer waiting for an answer.'],
                ]);
            }

            if (! $post->isOpen()) {
                throw ValidationException::withMessages([
                    'post' => ['This post is no longer open.'],
                ]);
            }

            if ($post->isExpired()) {
                throw ValidationException::withMessages([
                    'post' => ['This post has expired.'],
                ]);
            }

            if ($post->isLost()) {
                if ((int) $post->reward_amount > 0 && ! $post->hasHeldReward()) {
                    $this->escrowPostReward($poster, $post, 'Reward held for '.$post->number);
                }

                $rewardAmount = (int) $post->reward_amount;
                // The post holds the money for lost items; the claim must not
                // mirror those escrow flags or refunds would be paid twice.
                $escrowedAt = null;
                $escrowTransactionId = null;
            } else {
                $rewardAmount = (int) $locked->reward_amount;

                if ($rewardAmount > 0 && ! $locked->hasHeldReward()) {
                    $this->escrowClaimReward($locked->claimant, $locked, 'Reward held for found item #'.$post->number);
                    $locked->refresh();
                }

                $escrowedAt = $locked->reward_escrowed_at;
                $escrowTransactionId = $locked->reward_escrow_transaction_id;
            }

            $locked->forceFill([
                'status' => LostFoundClaim::STATUS_ACCEPTED,
                'accepted_at' => now(),
                'handover_code' => $this->handoverCode(),
                'reward_amount' => $rewardAmount,
                'reward_currency' => $post->reward_currency,
                'reward_escrowed_at' => $escrowedAt,
                'reward_escrow_transaction_id' => $escrowTransactionId,
                'expires_at' => now()->addDays($this->handoverDays()),
            ])->save();

            $post->forceFill([
                'status' => LostFoundPost::STATUS_MATCHED,
                'accepted_claim_id' => $locked->id,
            ])->save();

            $rejected = $this->rejectPendingClaims(
                $post,
                'Another claim was accepted first.',
                $locked->id,
            );

            return [$locked->refresh(), $rejected];
        });

        $fresh->loadMissing(['post.user', 'claimant']);

        $this->notifications->notify(
            $fresh->claimant,
            'lost_found.claim_accepted',
            'Your claim was accepted',
            'Arrange the handover for “'.$fresh->post->title.'”. The poster will confirm the handover code to release the reward.',
            [
                'post_id' => $fresh->post_id,
                'claim_id' => $fresh->id,
                'reward_amount' => (int) $fresh->reward_amount,
                'currency' => $fresh->reward_currency,
            ],
        );

        $this->notifyClaimants(
            $rejected,
            'lost_found.claim_rejected',
            'Claim declined',
            'Another claim was accepted for this post.',
            ['post_id' => $fresh->post_id],
        );

        return $fresh;
    }

    public function rejectClaim(User $poster, LostFoundClaim $claim, ?string $reason = null): LostFoundClaim
    {
        $this->assertEnabled();

        $fresh = DB::transaction(function () use ($poster, $claim, $reason): LostFoundClaim {
            /** @var LostFoundPost $post */
            $post = LostFoundPost::query()->whereKey($claim->post_id)->lockForUpdate()->firstOrFail();

            if ((int) $post->user_id !== (int) $poster->id) {
                abort(404);
            }

            /** @var LostFoundClaim $locked */
            $locked = LostFoundClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'claim' => ['Only a pending claim can be declined.'],
                ]);
            }

            $locked->forceFill([
                'status' => LostFoundClaim::STATUS_REJECTED,
                'rejected_at' => now(),
                'rejection_reason' => $reason === null ? null : $this->clean($reason, 255),
            ])->save();

            return $locked->refresh();
        });

        $fresh->loadMissing(['post.user', 'claimant']);

        $this->notifications->notify(
            $fresh->claimant,
            'lost_found.claim_rejected',
            'Claim declined',
            'Your claim for “'.$fresh->post->title.'” was declined.'.($fresh->rejection_reason ? ' Reason: '.$fresh->rejection_reason : ''),
            ['post_id' => $fresh->post_id, 'claim_id' => $fresh->id],
        );

        return $fresh;
    }

    public function withdrawClaim(User $claimant, LostFoundClaim $claim): LostFoundClaim
    {
        $this->assertEnabled();

        $fresh = DB::transaction(function () use ($claimant, $claim): LostFoundClaim {
            /** @var LostFoundClaim $locked */
            $locked = LostFoundClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->claimant_id !== (int) $claimant->id) {
                abort(404);
            }

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'claim' => ['Only a pending claim can be withdrawn.'],
                ]);
            }

            $locked->forceFill([
                'status' => LostFoundClaim::STATUS_WITHDRAWN,
                'withdrawn_at' => now(),
            ])->save();

            return $locked->refresh();
        });

        return $fresh->load(['post.user', 'claimant']);
    }

    public function cancelHandover(User $actor, LostFoundClaim $claim): LostFoundClaim
    {
        $this->assertEnabled();

        $fresh = DB::transaction(function () use ($actor, $claim): LostFoundClaim {
            /** @var LostFoundPost $post */
            $post = LostFoundPost::query()->whereKey($claim->post_id)->lockForUpdate()->firstOrFail();

            /** @var LostFoundClaim $locked */
            $locked = LostFoundClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            $this->assertParticipant($actor, $post, $locked);
            $this->assertPayer($actor, $post, $locked);

            if (! $locked->isAccepted()) {
                throw ValidationException::withMessages([
                    'claim' => ['Only an accepted handover can be cancelled.'],
                ]);
            }

            if ($locked->hasHeldReward()) {
                $this->refundClaimReward($locked, 'Reward returned after cancelled handover');
            }

            if ($post->isLost() && $post->hasHeldReward()) {
                $this->refundPostReward($post, 'Reward returned after cancelled handover');
            }

            $locked->forceFill([
                'status' => LostFoundClaim::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            $post->forceFill([
                'status' => LostFoundPost::STATUS_OPEN,
                'accepted_claim_id' => null,
                'reward_released_at' => null,
            ])->save();

            return $locked->refresh();
        });

        $fresh->loadMissing(['post.user', 'claimant']);

        $other = (int) $fresh->claimant_id === (int) $actor->id ? $fresh->post->user : $fresh->claimant;

        $this->notifications->notify(
            $other,
            'lost_found.handover_cancelled',
            'Handover cancelled',
            'The accepted handover for “'.$fresh->post->title.'” was cancelled. The post is open again.',
            ['post_id' => $fresh->post_id, 'claim_id' => $fresh->id],
        );

        return $fresh;
    }

    public function confirmHandover(User $payer, LostFoundClaim $claim, string $code): LostFoundClaim
    {
        $this->assertEnabled();

        $code = trim($code);

        if ($code === '') {
            throw ValidationException::withMessages([
                'handover_code' => ['Enter the handover code shown to the other person.'],
            ]);
        }

        [$fresh, $points] = DB::transaction(function () use ($payer, $claim, $code): array {
            /** @var LostFoundPost $post */
            $post = LostFoundPost::query()->whereKey($claim->post_id)->lockForUpdate()->firstOrFail();

            /** @var LostFoundClaim $locked */
            $locked = LostFoundClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            $this->assertParticipant($payer, $post, $locked);
            $this->assertPayer($payer, $post, $locked);

            if (! $locked->isAccepted()) {
                throw ValidationException::withMessages([
                    'claim' => ['This claim is not waiting for handover confirmation.'],
                ]);
            }

            if ($locked->isExpired()) {
                throw ValidationException::withMessages([
                    'claim' => ['The handover window has expired. Re-open a claim to try again.'],
                ]);
            }

            if (! hash_equals((string) $locked->handover_code, $code)) {
                throw ValidationException::withMessages([
                    'handover_code' => ['That handover code does not match.'],
                ]);
            }

            $points = $this->settleClaim($locked, $post, $payer, 'Handover confirmed', null);

            return [$locked->refresh(), $points];
        });

        $fresh->loadMissing(['post.user', 'claimant']);

        $this->notifySettlement($fresh, $points, 'lost_found.reward_paid', 'Reward released');

        return $fresh;
    }

    public function disputeClaim(User $actor, LostFoundClaim $claim, string $reason): LostFoundClaim
    {
        $this->assertEnabled();

        $reason = $this->clean($reason, 255);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['Describe what went wrong so support can help.'],
            ]);
        }

        $fresh = DB::transaction(function () use ($actor, $claim, $reason): LostFoundClaim {
            /** @var LostFoundPost $post */
            $post = LostFoundPost::query()->whereKey($claim->post_id)->lockForUpdate()->firstOrFail();

            /** @var LostFoundClaim $locked */
            $locked = LostFoundClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            $this->assertParticipant($actor, $post, $locked);

            if (! $locked->isAccepted()) {
                throw ValidationException::withMessages([
                    'claim' => ['Only an accepted handover can be disputed.'],
                ]);
            }

            $locked->forceFill([
                'status' => LostFoundClaim::STATUS_DISPUTED,
                'disputed_at' => now(),
                'dispute_reason' => $reason,
            ])->save();

            return $locked->refresh();
        });

        $fresh->loadMissing(['post.user', 'claimant']);

        $other = (int) $fresh->claimant_id === (int) $actor->id ? $fresh->post->user : $fresh->claimant;

        $this->notifications->notify(
            $other,
            'lost_found.disputed',
            'Handover disputed',
            'A dispute was opened for “'.$fresh->post->title.'”. Reward funds stay held until support resolves it.',
            ['post_id' => $fresh->post_id, 'claim_id' => $fresh->id],
        );

        $this->notifications->notifyAdmins(
            'lost_found.dispute_opened',
            'Lost and found dispute',
            'Claim #'.$fresh->id.' on “'.$fresh->post->title.'” needs review. Reason: '.$reason,
            [
                'post_id' => $fresh->post_id,
                'claim_id' => $fresh->id,
                'reporter_id' => $actor->id,
            ],
        );

        return $fresh;
    }

    public function adminResolve(User $admin, LostFoundClaim $claim, string $outcome, ?string $note = null): LostFoundClaim
    {
        $outcome = strtolower(trim($outcome));

        if (! in_array($outcome, ['release', 'refund'], true)) {
            throw ValidationException::withMessages([
                'outcome' => ['Choose release or refund.'],
            ]);
        }

        [$fresh, $points] = DB::transaction(function () use ($claim, $outcome, $note): array {
            /** @var LostFoundPost $post */
            $post = LostFoundPost::query()->whereKey($claim->post_id)->lockForUpdate()->firstOrFail();

            /** @var LostFoundClaim $locked */
            $locked = LostFoundClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [LostFoundClaim::STATUS_ACCEPTED, LostFoundClaim::STATUS_DISPUTED], true)) {
                throw ValidationException::withMessages([
                    'claim' => ['Only an accepted or disputed claim can be resolved.'],
                ]);
            }

            $note = $note === null ? null : $this->clean($note, 255);
            $points = 0;

            if ($outcome === 'release') {
                $payer = $post->isLost() ? $post->user : $locked->claimant;
                $points = $this->settleClaim($locked, $post, $payer, 'Support released the reward', $note);
            } else {
                if ($locked->hasHeldReward()) {
                    $this->refundClaimReward($locked, 'Support refunded the reward');
                }

                if ($post->hasHeldReward()) {
                    $this->refundPostReward($post, 'Support refunded the reward');
                }

                $locked->forceFill([
                    'status' => LostFoundClaim::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'resolution_note' => $note ?? 'Refunded by support',
                ])->save();

                $rejected = $this->rejectPendingClaims($post, 'Support closed this post.');

                $post->forceFill([
                    'status' => LostFoundPost::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'accepted_claim_id' => null,
                ])->save();

                $this->notifyClaimants(
                    $rejected,
                    'lost_found.post_cancelled',
                    'Claim closed',
                    'Support closed this post.',
                    ['post_id' => $post->id],
                );
            }

            return [$locked->refresh(), $points];
        });

        $fresh->loadMissing(['post.user', 'claimant']);

        $this->notifications->notify(
            $fresh->post->user,
            'lost_found.admin_resolved',
            'Lost and found case resolved',
            'Support resolved claim #'.$fresh->id.' for “'.$fresh->post->title.'” with outcome: '.$outcome.'.',
            ['post_id' => $fresh->post_id, 'claim_id' => $fresh->id, 'outcome' => $outcome],
        );

        $this->notifications->notify(
            $fresh->claimant,
            'lost_found.admin_resolved',
            'Lost and found case resolved',
            'Support resolved your claim #'.$fresh->id.' for “'.$fresh->post->title.'” with outcome: '.$outcome.'.',
            ['post_id' => $fresh->post_id, 'claim_id' => $fresh->id, 'outcome' => $outcome],
        );

        return $fresh;
    }

    public function adminCancelPost(User $admin, LostFoundPost $post, ?string $reason = null): LostFoundPost
    {
        [$fresh, $rejected] = DB::transaction(function () use ($post, $reason): array {
            /** @var LostFoundPost $locked */
            $locked = LostFoundPost::query()->whereKey($post->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCompleted()) {
                throw ValidationException::withMessages([
                    'post' => ['Completed posts cannot be cancelled.'],
                ]);
            }

            $note = $reason === null ? null : $this->clean($reason, 255);

            if ($locked->accepted_claim_id !== null) {
                /** @var LostFoundClaim|null $accepted */
                $accepted = LostFoundClaim::query()->whereKey($locked->accepted_claim_id)->lockForUpdate()->first();

                if ($accepted !== null) {
                    if ($accepted->hasHeldReward()) {
                        $this->refundClaimReward($accepted, 'Support cancelled the post');
                    }

                    $accepted->forceFill([
                        'status' => LostFoundClaim::STATUS_CANCELLED,
                        'cancelled_at' => now(),
                        'resolution_note' => $note ?? 'Cancelled by support',
                    ])->save();
                }
            }

            $rejected = $this->rejectPendingClaims($locked, 'Support cancelled this post.');

            if ($locked->hasHeldReward()) {
                $this->refundPostReward($locked, 'Support cancelled post '.$locked->number);
            }

            $locked->forceFill([
                'status' => LostFoundPost::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'accepted_claim_id' => null,
            ])->save();

            return [$locked->refresh(), $rejected];
        });

        $this->notifications->notify(
            $fresh->user,
            'lost_found.post_cancelled',
            'Post cancelled by support',
            'Support cancelled “'.$fresh->title.'”. Any held reward was returned to your wallet.',
            ['post_id' => $fresh->id],
        );

        $this->notifyClaimants(
            $rejected,
            'lost_found.post_cancelled',
            'Claim closed',
            'Support cancelled this post, so the claim is no longer active.',
            ['post_id' => $fresh->id],
        );

        return $fresh;
    }

    /**
     * Expire open posts and unconfirmed handovers, returning every held reward.
     */
    public function expireDue(): int
    {
        $expired = 0;

        LostFoundClaim::query()
            ->where('status', LostFoundClaim::STATUS_ACCEPTED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function (Collection $claims) use (&$expired): void {
                foreach ($claims as $claim) {
                    $processed = DB::transaction(function () use ($claim): ?array {
                        /** @var LostFoundPost $post */
                        $post = LostFoundPost::query()->whereKey($claim->post_id)->lockForUpdate()->first();

                        if ($post === null) {
                            return null;
                        }

                        /** @var LostFoundClaim|null $locked */
                        $locked = LostFoundClaim::query()->whereKey($claim->id)->lockForUpdate()->first();

                        if ($locked === null || ! $locked->isAccepted() || ! $locked->isExpired()) {
                            return null;
                        }

                        if ($locked->hasHeldReward()) {
                            $this->refundClaimReward($locked, 'Handover window expired');
                        }

                        $locked->forceFill([
                            'status' => LostFoundClaim::STATUS_EXPIRED,
                            'expires_at' => now(),
                        ])->save();

                        if ((int) $post->accepted_claim_id === (int) $locked->id) {
                            if ($post->hasHeldReward()) {
                                $this->refundPostReward($post, 'Post expired without a confirmed handover');
                            }

                            $post->forceFill([
                                'status' => LostFoundPost::STATUS_EXPIRED,
                                'accepted_claim_id' => null,
                            ])->save();
                        }

                        return [
                            'post_id' => $locked->post_id,
                            'poster_id' => (int) $post->user_id,
                            'claimant_id' => (int) $locked->claimant_id,
                            'title' => (string) $post->title,
                            'refunded' => $locked->reward_refunded_at !== null
                                || $post->reward_refunded_at !== null,
                        ];
                    });

                    if ($processed !== null) {
                        $expired++;

                        $body = $processed['refunded']
                            ? 'The handover window expired. The held reward was returned to the payer.'
                            : 'The handover window expired before the handover was confirmed.';

                        $this->notifications->notify(
                            $processed['poster_id'],
                            'lost_found.handover_expired',
                            'Handover expired',
                            'The handover for “'.$processed['title'].'” expired. '.$body,
                            ['post_id' => $processed['post_id']],
                        );

                        $this->notifications->notify(
                            $processed['claimant_id'],
                            'lost_found.handover_expired',
                            'Handover expired',
                            'The handover for “'.$processed['title'].'” expired. '.$body,
                            ['post_id' => $processed['post_id']],
                        );
                    }
                }
            });

        LostFoundPost::query()
            ->where('status', LostFoundPost::STATUS_OPEN)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function (Collection $posts) use (&$expired): void {
                foreach ($posts as $post) {
                    $processed = DB::transaction(function () use ($post): ?array {
                        /** @var LostFoundPost|null $locked */
                        $locked = LostFoundPost::query()->whereKey($post->id)->lockForUpdate()->first();

                        if ($locked === null || ! $locked->isOpen() || ! $locked->isExpired()) {
                            return null;
                        }

                        $rejected = $this->rejectPendingClaims($locked, 'This post expired.');

                        if ($locked->hasHeldReward()) {
                            $this->refundPostReward($locked, 'Post expired without a match');
                        }

                        $locked->forceFill([
                            'status' => LostFoundPost::STATUS_EXPIRED,
                            'accepted_claim_id' => null,
                        ])->save();

                        return [
                            'post_id' => $locked->id,
                            'poster_id' => $locked->user_id,
                            'rejected' => $rejected,
                        ];
                    });

                    if ($processed !== null) {
                        $expired++;

                        $this->notifications->notify(
                            $processed['poster_id'],
                            'lost_found.post_expired',
                            'Post expired',
                            'Your lost and found post expired. Any held reward was returned to your wallet.',
                            ['post_id' => $processed['post_id']],
                        );

                        $this->notifyClaimants(
                            $processed['rejected'],
                            'lost_found.post_expired',
                            'Post expired',
                            'This post expired before the handover.',
                            ['post_id' => $processed['post_id']],
                        );
                    }
                }
            });

        return $expired;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentPost(LostFoundPost $post, ?User $viewer): array
    {
        $post->loadMissing(['user', 'acceptedClaim.claimant']);

        $isOwner = $viewer !== null && (int) $viewer->id === (int) $post->user_id;
        $viewerClaim = null;

        if ($viewer !== null) {
            $viewerClaim = $post->relationLoaded('claims')
                ? $post->claims->firstWhere('claimant_id', $viewer->id)
                : LostFoundClaim::query()
                    ->with(['post.user', 'claimant'])
                    ->where('post_id', $post->id)
                    ->where('claimant_id', $viewer->id)
                    ->first();
        }

        $accepted = $post->acceptedClaim;
        $canSeeContact = $isOwner || ($viewerClaim !== null && (int) $viewerClaim->id === (int) $post->accepted_claim_id);

        return [
            'id' => $post->id,
            'number' => $post->number,
            'type' => $post->type,
            'category' => $post->category,
            'category_label' => $post->categoryLabel(),
            'title' => $post->title,
            'description' => $post->description,
            'location' => [
                'label' => $post->location_label,
                'latitude' => $post->latitude,
                'longitude' => $post->longitude,
            ],
            'distance_km' => $post->getAttribute('distance_km'),
            'occurred_at' => optional($post->occurred_at)->toDateString(),
            'reward' => [
                'amount' => (int) $post->reward_amount,
                'currency' => $post->reward_currency,
                'held' => $post->hasHeldReward(),
                'paid' => $post->reward_released_at !== null,
                'refunded' => $post->reward_refunded_at !== null,
            ],
            'status' => $post->status,
            'status_label' => $post->statusLabel(),
            'photo_url' => $this->photos->url($post->photo_path),
            'contact_note' => $canSeeContact ? $post->contact_note : null,
            'poster' => $this->userSummary($post->user, $viewer),
            'is_owner' => $isOwner,
            'claims_count' => (int) $post->claims_count,
            'accepted_claim' => $accepted === null ? null : [
                'id' => $accepted->id,
                'status' => $accepted->status,
                'claimant' => $this->userSummary($accepted->claimant, $viewer),
            ],
            'viewer_claim' => $viewerClaim === null ? null : $this->presentClaim($viewerClaim, $viewer),
            'can' => [
                'edit' => $isOwner && $post->canBeEdited(),
                'cancel' => $isOwner && ! $post->isClosed() && $post->accepted_claim_id === null,
                'claim' => ! $isOwner
                    && $post->isOpen()
                    && ! $post->isExpired()
                    && ($viewerClaim === null || $viewerClaim->isClosed()),
                'review_claims' => $isOwner && $post->isOpen(),
            ],
            'views_count' => (int) $post->views_count,
            'expires_at' => optional($post->expires_at)->toIso8601String(),
            'resolved_at' => optional($post->resolved_at)->toIso8601String(),
            'cancelled_at' => optional($post->cancelled_at)->toIso8601String(),
            'created_at' => optional($post->created_at)->toIso8601String(),
            'updated_at' => optional($post->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentClaim(LostFoundClaim $claim, ?User $viewer): array
    {
        $claim->loadMissing(['post.user', 'claimant']);

        $post = $claim->post;
        $isPoster = $viewer !== null && (int) $viewer->id === (int) $post->user_id;
        $isClaimant = $viewer !== null && (int) $viewer->id === (int) $claim->claimant_id;
        $isParticipant = $isPoster || $isClaimant;
        $canReadPrivate = $isParticipant || ($viewer !== null && $viewer->isAdmin());
        $payerId = $post->isLost() ? (int) $post->user_id : (int) $claim->claimant_id;
        $receiverId = $post->isLost() ? (int) $claim->claimant_id : (int) $post->user_id;

        $role = match (true) {
            $isPoster && $payerId === (int) $viewer?->id => 'payer',
            $isPoster => 'poster',
            $isClaimant && $payerId === (int) $viewer?->id => 'payer',
            $isClaimant => 'receiver',
            default => 'observer',
        };

        return [
            'id' => $claim->id,
            'status' => $claim->status,
            'status_label' => $claim->statusLabel(),
            'message' => $canReadPrivate ? $claim->message : null,
            'proof_note' => $canReadPrivate ? $claim->proof_note : null,
            'contact_phone' => $canReadPrivate ? $claim->contact_phone : null,
            'reward' => [
                'amount' => (int) $claim->reward_amount,
                'currency' => $claim->reward_currency,
                'held' => $claim->hasHeldReward(),
                'paid' => $claim->reward_released_at !== null,
                'refunded' => $claim->reward_refunded_at !== null,
            ],
            'handover_code' => $isParticipant
                && $claim->isAccepted()
                && $receiverId === (int) $viewer?->id
                ? $claim->handover_code
                : null,
            'payer_id' => $payerId,
            'receiver_id' => $receiverId,
            'viewer_role' => $role,
            'post' => [
                'id' => $post->id,
                'number' => $post->number,
                'type' => $post->type,
                'title' => $post->title,
                'status' => $post->status,
                'poster' => $this->userSummary($post->user, $viewer),
            ],
            'claimant' => $this->userSummary($claim->claimant, $viewer),
            'rejection_reason' => $canReadPrivate ? $claim->rejection_reason : null,
            'dispute_reason' => $canReadPrivate ? $claim->dispute_reason : null,
            'resolution_note' => $canReadPrivate ? $claim->resolution_note : null,
            'can' => [
                'accept' => $isPoster && $claim->isPending(),
                'reject' => $isPoster && $claim->isPending(),
                'withdraw' => $isClaimant && $claim->isPending(),
                'cancel' => $isParticipant
                    && $payerId === (int) $viewer?->id
                    && $claim->isAccepted(),
                'confirm' => $isParticipant
                    && $payerId === (int) $viewer?->id
                    && $claim->isAccepted(),
                'dispute' => $isParticipant && $claim->isAccepted(),
            ],
            'accepted_at' => optional($claim->accepted_at)->toIso8601String(),
            'rejected_at' => optional($claim->rejected_at)->toIso8601String(),
            'withdrawn_at' => optional($claim->withdrawn_at)->toIso8601String(),
            'cancelled_at' => optional($claim->cancelled_at)->toIso8601String(),
            'completed_at' => optional($claim->completed_at)->toIso8601String(),
            'disputed_at' => optional($claim->disputed_at)->toIso8601String(),
            'expires_at' => optional($claim->expires_at)->toIso8601String(),
            'created_at' => optional($claim->created_at)->toIso8601String(),
            'updated_at' => optional($claim->updated_at)->toIso8601String(),
        ];
    }

    /**
     * Claims received on a post the viewer owns.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_before_id: int|null}
     */
    public function claimsOnPost(User $viewer, LostFoundPost $post, array $filters = []): array
    {
        if ((int) $post->user_id !== (int) $viewer->id) {
            abort(404);
        }

        $limit = max(1, min(50, (int) ($filters['limit'] ?? 30)));

        $query = LostFoundClaim::query()
            ->with(['post.user', 'claimant'])
            ->where('post_id', $post->id)
            ->latest('id');

        if (! empty($filters['status']) && in_array($filters['status'], LostFoundClaim::STATUSES, true)) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        $claims = $query->limit($limit + 1)->get();
        $hasMore = $claims->count() > $limit;
        $page = $claims->take($limit);

        return [
            'data' => $page
                ->map(fn (LostFoundClaim $claim) => $this->presentClaim($claim, $viewer))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? (int) $page->last()->id : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_before_id: int|null}
     */
    public function adminPosts(User $viewer, array $filters): array
    {
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 30)));

        $query = LostFoundPost::query()
            ->with(['user', 'acceptedClaim.claimant'])
            ->latest('id');

        if (! empty($filters['status']) && in_array($filters['status'], LostFoundPost::STATUSES, true)) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['type']) && in_array($filters['type'], LostFoundPost::TYPES, true)) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['category']) && in_array($filters['category'], LostFoundPost::CATEGORIES, true)) {
            $query->where('category', $filters['category']);
        }

        if (! empty($filters['reward_only'])) {
            $query->where('reward_amount', '>', 0);
        }

        if (! empty($filters['q'])) {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('number', 'like', $term)
                    ->orWhere('location_label', 'like', $term);
            });
        }

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        $posts = $query->limit($limit + 1)->get();
        $hasMore = $posts->count() > $limit;
        $page = $posts->take($limit);

        return [
            'data' => $page
                ->map(fn (LostFoundPost $post) => $this->presentPost($post, $viewer))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? (int) $page->last()->id : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_before_id: int|null}
     */
    public function adminClaims(User $viewer, array $filters): array
    {
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 30)));

        $query = LostFoundClaim::query()
            ->with(['post.user', 'claimant'])
            ->latest('id');

        if (! empty($filters['status']) && in_array($filters['status'], LostFoundClaim::STATUSES, true)) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['post_id'])) {
            $query->where('post_id', (int) $filters['post_id']);
        }

        if (isset($filters['claimant_id'])) {
            $query->where('claimant_id', (int) $filters['claimant_id']);
        }

        if (! empty($filters['q'])) {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('message', 'like', $term)
                    ->orWhere('proof_note', 'like', $term)
                    ->orWhereHas('post', fn (Builder $post) => $post
                        ->where('title', 'like', $term)
                        ->orWhere('number', 'like', $term));
            });
        }

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        $claims = $query->limit($limit + 1)->get();
        $hasMore = $claims->count() > $limit;
        $page = $claims->take($limit);

        return [
            'data' => $page
                ->map(fn (LostFoundClaim $claim) => $this->presentClaim($claim, $viewer))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? (int) $page->last()->id : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function adminOverview(): array
    {
        return [
            'posts' => [
                'total' => LostFoundPost::query()->count(),
                'open' => LostFoundPost::query()->where('status', LostFoundPost::STATUS_OPEN)->count(),
                'matched' => LostFoundPost::query()->where('status', LostFoundPost::STATUS_MATCHED)->count(),
                'completed' => LostFoundPost::query()->where('status', LostFoundPost::STATUS_COMPLETED)->count(),
                'cancelled' => LostFoundPost::query()->where('status', LostFoundPost::STATUS_CANCELLED)->count(),
                'expired' => LostFoundPost::query()->where('status', LostFoundPost::STATUS_EXPIRED)->count(),
                'with_held_reward' => LostFoundPost::query()
                    ->where('reward_amount', '>', 0)
                    ->whereNotNull('reward_escrowed_at')
                    ->whereNull('reward_released_at')
                    ->whereNull('reward_refunded_at')
                    ->count(),
            ],
            'claims' => [
                'total' => LostFoundClaim::query()->count(),
                'pending' => LostFoundClaim::query()->where('status', LostFoundClaim::STATUS_PENDING)->count(),
                'accepted' => LostFoundClaim::query()->where('status', LostFoundClaim::STATUS_ACCEPTED)->count(),
                'disputed' => LostFoundClaim::query()->where('status', LostFoundClaim::STATUS_DISPUTED)->count(),
                'completed' => LostFoundClaim::query()->where('status', LostFoundClaim::STATUS_COMPLETED)->count(),
            ],
            'rewards' => [
                'held' => (int) LostFoundPost::query()
                    ->where('reward_amount', '>', 0)
                    ->whereNotNull('reward_escrowed_at')
                    ->whereNull('reward_released_at')
                    ->whereNull('reward_refunded_at')
                    ->sum('reward_amount')
                    + (int) LostFoundClaim::query()
                        ->where('reward_amount', '>', 0)
                        ->whereNotNull('reward_escrowed_at')
                        ->whereNull('reward_released_at')
                        ->whereNull('reward_refunded_at')
                        ->sum('reward_amount'),
                'paid' => (int) LostFoundClaim::query()
                    ->whereNotNull('reward_released_at')
                    ->sum('reward_amount'),
            ],
        ];
    }

    private function baseQuery(User $viewer): Builder
    {
        return LostFoundPost::query()
            ->with([
                'user',
                'acceptedClaim.claimant',
                'claims' => fn ($query) => $query->where('claimant_id', $viewer->id),
            ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['type']) && in_array($filters['type'], LostFoundPost::TYPES, true)) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['category']) && in_array($filters['category'], LostFoundPost::CATEGORIES, true)) {
            $query->where('category', $filters['category']);
        }

        if (! empty($filters['mine'])) {
            $query->where('user_id', (int) $filters['viewer_id']);
        }

        if (! empty($filters['claimed'])) {
            $query->whereHas('claims', fn (Builder $claims) => $claims->where('claimant_id', (int) $filters['viewer_id']));
        }

        if (! empty($filters['reward_only'])) {
            $query->where('reward_amount', '>', 0);
        }

        if (! empty($filters['q'])) {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('location_label', 'like', $term)
                    ->orWhere('number', 'like', $term);
            });
        }

        if ($this->hasCoordinates($filters)) {
            $radius = max(0.5, min(100.0, (float) ($filters['radius_km'] ?? 10)));
            $lat = (float) $filters['latitude'];
            $lng = (float) $filters['longitude'];
            $latDelta = $radius / 111.0;
            $lngDelta = $radius / max(0.01, 111.0 * cos(deg2rad($lat)));

            $query->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->whereBetween('latitude', [$lat - $latDelta, $lat + $latDelta])
                ->whereBetween('longitude', [$lng - $lngDelta, $lng + $lngDelta]);
        }
    }

    /**
     * @return Collection<int, LostFoundPost>
     */
    private function nearby(Builder $query, float $lat, float $lng, int $limit, float $radius): Collection
    {
        $posts = $query->limit(max(50, min(200, $limit * 4)))->get();

        return $posts
            ->filter(function (LostFoundPost $post) use ($lat, $lng, $radius): bool {
                $distance = $this->distanceKm($lat, $lng, (float) $post->latitude, (float) $post->longitude);

                if ($distance > $radius) {
                    return false;
                }

                $post->setAttribute('distance_km', round($distance, 2));

                return true;
            })
            ->sortBy(fn (LostFoundPost $post) => (float) $post->getAttribute('distance_km'))
            ->values()
            ->take($limit);
    }

    /**
     * Settle an accepted claim exactly once: pay the receiver, complete both
     * records and award loyalty points to the finder.
     */
    private function settleClaim(
        LostFoundClaim $claim,
        LostFoundPost $post,
        User $payer,
        string $description,
        ?string $note,
    ): int {
        if ($claim->reward_amount > 0) {
            if ($post->isLost() && ! $post->hasHeldReward()) {
                $this->escrowPostReward($payer, $post, 'Reward re-held for '.$post->number);
            }

            if ($post->isFound() && ! $claim->hasHeldReward()) {
                $this->escrowClaimReward($payer, $claim, 'Reward re-held for found item #'.$post->number);
            }

            $finder = $post->isLost() ? $claim->claimant : $post->user;

            $transaction = $this->wallets->credit(
                $finder,
                (int) $claim->reward_amount,
                WalletTransaction::REASON_FOUND_LOST_REWARD_PAID,
                $claim,
                $description.' for '.$post->number,
                [
                    'post_id' => $post->id,
                    'post_type' => $post->type,
                    'claim_id' => $claim->id,
                    'reward_amount' => (int) $claim->reward_amount,
                ],
            );

            $claim->forceFill([
                'reward_released_at' => now(),
                'payout_transaction_id' => $transaction->id,
                'resolution_note' => $note,
            ])->save();

            $post->forceFill(['reward_released_at' => now()])->save();
        } else {
            $claim->forceFill(['resolution_note' => $note])->save();
        }

        $claim->forceFill([
            'status' => LostFoundClaim::STATUS_COMPLETED,
            'completed_at' => now(),
        ])->save();

        $post->forceFill([
            'status' => LostFoundPost::STATUS_COMPLETED,
            'resolved_at' => now(),
        ])->save();

        $finder = $post->isLost() ? $claim->claimant : $post->user;
        $points = $this->pointsForReward((int) $claim->reward_amount);

        if ($points > 0 && EarnProgram::enabled(LoyaltyTransaction::SOURCE_FOUND_LOST_RETURN)) {
            $this->loyalty->creditWithSource(
                $finder,
                $points,
                LoyaltyTransaction::REASON_EARNED,
                LoyaltyTransaction::SOURCE_FOUND_LOST_RETURN,
                (int) $claim->id,
                'Returned '.$post->title,
            );
        }

        return $points;
    }

    private function notifySettlement(LostFoundClaim $claim, int $points, string $type, string $title): void
    {
        $post = $claim->post;
        $poster = $post->user;
        $finder = $post->isLost() ? $claim->claimant : $poster;
        $payer = $post->isLost() ? $poster : $claim->claimant;
        $amount = (int) $claim->reward_amount;

        $body = $amount > 0
            ? Money::format($amount, $claim->reward_currency).' was released for “'.$post->title.'”.'
            : 'The handover for “'.$post->title.'” was confirmed.';

        if ($points > 0) {
            $body .= ' '.number_format($points).' reward points were added.';
        }

        $this->notifications->notify(
            $finder,
            $type,
            $title,
            $body,
            [
                'post_id' => $post->id,
                'claim_id' => $claim->id,
                'amount' => $amount,
                'currency' => $claim->reward_currency,
                'points' => $points,
                'wallet_transaction_id' => $claim->payout_transaction_id,
            ],
        );

        $this->notifications->notify(
            $payer,
            'lost_found.handover_completed',
            'Handover completed',
            'Thanks for closing the loop on “'.$post->title.'”.',
            [
                'post_id' => $post->id,
                'claim_id' => $claim->id,
                'amount' => $amount,
                'currency' => $claim->reward_currency,
            ],
        );
    }

    /**
     * @return Collection<int, LostFoundClaim>
     */
    private function rejectPendingClaims(
        LostFoundPost $post,
        string $reason,
        ?int $exceptClaimId = null,
    ): Collection {
        $ids = LostFoundClaim::query()
            ->where('post_id', $post->id)
            ->where('status', LostFoundClaim::STATUS_PENDING)
            ->when($exceptClaimId !== null, fn (Builder $query) => $query->where('id', '!=', $exceptClaimId))
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return new Collection;
        }

        LostFoundClaim::query()->whereIn('id', $ids)->update([
            'status' => LostFoundClaim::STATUS_REJECTED,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
            'updated_at' => now(),
        ]);

        return LostFoundClaim::query()
            ->with(['post.user', 'claimant'])
            ->whereIn('id', $ids)
            ->get();
    }

    private function escrowPostReward(User $owner, LostFoundPost $post, string $description): ?WalletTransaction
    {
        if ((int) $post->reward_amount <= 0 || $post->hasHeldReward()) {
            return null;
        }

        $this->assertRewardAccount($owner);

        $transaction = $this->wallets->debit(
            $owner,
            (int) $post->reward_amount,
            WalletTransaction::REASON_FOUND_LOST_REWARD_ESCROW,
            $post,
            $description,
            ['post_id' => $post->id, 'post_type' => $post->type],
        );

        $post->forceFill([
            'reward_escrowed_at' => now(),
            'reward_escrow_transaction_id' => $transaction->id,
            'reward_refunded_at' => null,
        ])->save();

        return $transaction;
    }

    private function escrowClaimReward(User $payer, LostFoundClaim $claim, string $description): ?WalletTransaction
    {
        if ((int) $claim->reward_amount <= 0 || $claim->hasHeldReward()) {
            return null;
        }

        $this->assertRewardAccount($payer);

        $transaction = $this->wallets->debit(
            $payer,
            (int) $claim->reward_amount,
            WalletTransaction::REASON_FOUND_LOST_REWARD_ESCROW,
            $claim,
            $description,
            ['post_id' => $claim->post_id, 'claim_id' => $claim->id],
        );

        $claim->forceFill([
            'reward_escrowed_at' => now(),
            'reward_escrow_transaction_id' => $transaction->id,
            'reward_refunded_at' => null,
        ])->save();

        return $transaction;
    }

    private function refundPostReward(LostFoundPost $post, string $description): ?WalletTransaction
    {
        if (! $post->hasHeldReward()) {
            return null;
        }

        $transaction = $this->wallets->credit(
            $post->user,
            (int) $post->reward_amount,
            WalletTransaction::REASON_FOUND_LOST_REWARD_REFUND,
            $post,
            $description,
            ['post_id' => $post->id, 'post_type' => $post->type],
        );

        $post->forceFill([
            'reward_refunded_at' => now(),
        ])->save();

        return $transaction;
    }

    private function refundClaimReward(LostFoundClaim $claim, string $description): ?WalletTransaction
    {
        if (! $claim->hasHeldReward()) {
            return null;
        }

        $transaction = $this->wallets->credit(
            $claim->claimant,
            (int) $claim->reward_amount,
            WalletTransaction::REASON_FOUND_LOST_REWARD_REFUND,
            $claim,
            $description,
            ['post_id' => $claim->post_id, 'claim_id' => $claim->id],
        );

        $claim->forceFill(['reward_refunded_at' => now()])->save();

        return $transaction;
    }

    private function assertEnabled(): void
    {
        abort_unless($this->enabled(), 404, 'Lost and found is not available.');
    }

    private function assertParticipant(User $actor, LostFoundPost $post, LostFoundClaim $claim): void
    {
        if ((int) $actor->id !== (int) $post->user_id && (int) $actor->id !== (int) $claim->claimant_id) {
            abort(404);
        }
    }

    private function assertPayer(User $actor, LostFoundPost $post, LostFoundClaim $claim): void
    {
        $payerId = $post->isLost() ? (int) $post->user_id : (int) $claim->claimant_id;

        if ((int) $actor->id !== $payerId) {
            abort(403, 'Only the person paying the reward can confirm or cancel this handover.');
        }
    }

    private function assertRewardAccount(User $user): void
    {
        if ($user->isBanned() || $user->isDeactivated()) {
            throw ValidationException::withMessages([
                'wallet' => ['This account cannot move reward money right now.'],
            ]);
        }
    }

    private function normalizeReward(int $amount): int
    {
        if ($amount < 0) {
            throw ValidationException::withMessages([
                'reward_amount' => ['The reward cannot be negative.'],
            ]);
        }

        if ($amount === 0) {
            return 0;
        }

        $min = $this->rewardMin();
        $max = $this->rewardMax();

        if ($amount < $min || $amount > $max) {
            throw ValidationException::withMessages([
                'reward_amount' => ["The reward must be between {$min} and {$max} {$this->currency()}."],
            ]);
        }

        return $amount;
    }

    private function pointsForReward(int $rewardAmount): int
    {
        return max(0, $this->finderPoints())
            + intdiv(max(0, $rewardAmount), 1000) * max(0, $this->rewardPointsPerThousand());
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function hasCoordinates(array $filters): bool
    {
        return isset($filters['latitude'], $filters['longitude'])
            && is_numeric($filters['latitude'])
            && is_numeric($filters['longitude']);
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
    }

    /**
     * @param  Collection<int, LostFoundClaim>  $claims
     */
    private function notifyClaimants(
        Collection $claims,
        string $type,
        string $title,
        string $body,
        array $data = [],
    ): void {
        foreach ($claims as $claim) {
            $this->notifications->notify(
                (int) $claim->claimant_id,
                $type,
                $title,
                $body,
                $data + ['post_id' => $claim->post_id, 'claim_id' => $claim->id],
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function userSummary(?User $user, ?User $viewer): ?array
    {
        if ($user === null) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->displayName(),
            'username' => $user->username,
            'avatar_url' => app(AvatarStorage::class)->visibleFor(
                $user,
                $viewer,
                $viewer !== null && (int) $viewer->id === (int) $user->id,
            ),
        ];
    }

    private function clean(mixed $value, int $limit): string
    {
        return Str::limit(trim((string) $value), $limit, '');
    }

    private function number(): string
    {
        do {
            $number = 'LF-'.now()->format('ymd').strtoupper(Str::random(8));
        } while (LostFoundPost::query()->where('number', $number)->exists());

        return $number;
    }

    private function handoverCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function currency(): string
    {
        return (string) config('atutu.lost_found.currency', 'MMK');
    }

    private function rewardMin(): int
    {
        return max(1, (int) config('atutu.lost_found.reward_min', 100));
    }

    private function rewardMax(): int
    {
        return max($this->rewardMin(), (int) config('atutu.lost_found.reward_max', 5000000));
    }

    private function maxOpenPosts(): int
    {
        return max(1, (int) config('atutu.lost_found.max_open_posts', 20));
    }

    private function postTtlDays(): int
    {
        return max(1, (int) config('atutu.lost_found.post_ttl_days', 30));
    }

    private function handoverDays(): int
    {
        return max(1, (int) config('atutu.lost_found.handover_days', 3));
    }

    private function photoMaxKb(): int
    {
        return max(256, (int) config('atutu.lost_found.photo_max_kb', 4096));
    }

    private function finderPoints(): int
    {
        return max(0, (int) config('atutu.lost_found.points.finder_return', 50));
    }

    private function rewardPointsPerThousand(): int
    {
        return max(0, (int) config('atutu.lost_found.points.per_1000_reward', 1));
    }
}
