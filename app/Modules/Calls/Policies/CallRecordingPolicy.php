<?php

namespace App\Modules\Calls\Policies;

use App\Modules\Calls\Models\CallRecording;
use App\Modules\Users\Models\User;

/**
 * Consent model for call recording, chosen as the conservative default:
 *
 *  - any joined participant may start a recording, because the capture happens on
 *    their own device and the platform does not pre-approve what a person keeps;
 *  - starting is announced to every participant immediately, and the notice is
 *    persisted on the row so it survives a reconnect;
 *  - any participant may stop it, and stopping ends it for everyone — so a person
 *    who objects is never stuck being recorded;
 *  - recordings are readable only by the participants of that call. Admins are
 *    deliberately excluded: a call log is the most sensitive artifact the platform
 *    holds and there is no business need yet that justifies opening it to staff.
 */
class CallRecordingPolicy
{
    public function view(User $user, CallRecording $recording): bool
    {
        return $this->participant($user, $recording);
    }

    public function download(User $user, CallRecording $recording): bool
    {
        return $this->view($user, $recording) && $recording->isDownloadable();
    }

    public function start(User $user, CallRecording $recording): bool
    {
        return $this->participant($user, $recording);
    }

    /**
     * Stopping is the consent lever, so it is not limited to whoever started it.
     */
    public function stop(User $user, CallRecording $recording): bool
    {
        return $this->participant($user, $recording);
    }

    /**
     * Only the device that captured the call can hand the bytes over. Accepting an
     * upload from anyone else would let a participant plant a recording they did not
     * make under the notice that named the real recorder.
     */
    public function upload(User $user, CallRecording $recording): bool
    {
        return $recording->recorder_id === $user->id
            && $recording->status === CallRecording::STATUS_PENDING;
    }

    public function delete(User $user, CallRecording $recording): bool
    {
        return $recording->recorder_id === $user->id;
    }

    private function participant(User $user, CallRecording $recording): bool
    {
        $recording->loadMissing('call.participants');

        return $recording->call !== null
            && $recording->call->hasParticipant($user->id)
            && $recording->status !== CallRecording::STATUS_EXPIRED;
    }
}
