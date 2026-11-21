<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobApplicationAnswer;
use App\Modules\Jobs\Models\JobApplicationEvent;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobScreeningQuestion;
use App\Modules\Jobs\Support\JobText;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class JobScreeningService
{
    public function enabled(): bool
    {
        return (bool) config('atutu.jobs.easy_apply.enabled', true);
    }

    public function maxQuestions(): int
    {
        return max(1, (int) config('atutu.jobs.easy_apply.max_questions', 8));
    }

    /**
     * @return Collection<int, JobScreeningQuestion>
     */
    public function forPosting(JobPosting $posting): Collection
    {
        return $posting->screeningQuestions()->get();
    }

    /**
     * Replace the question set of a posting. LinkedIn asks candidates the same
     * kickoff questions on every application, so the previous answers stay
     * attached to their own applications and are never re-used here.
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @return Collection<int, JobScreeningQuestion>
     */
    public function sync(JobPosting $posting, array $questions): Collection
    {
        $max = $this->maxQuestions();

        if (count($questions) > $max) {
            throw ValidationException::withMessages([
                'questions' => ['Ask at most '.$max.' screening questions.'],
            ]);
        }

        $rows = [];
        $position = 0;

        foreach ($questions as $index => $question) {
            if (! is_array($question)) {
                throw ValidationException::withMessages([
                    'questions.'.((string) $index) => ['Each question needs a prompt.'],
                ]);
            }

            $prompt = JobText::nullify($question['prompt'] ?? null);

            if ($prompt === null) {
                throw ValidationException::withMessages([
                    'questions.'.((string) $index).'.prompt' => ['Write the question your candidates must answer.'],
                ]);
            }

            $type = (string) ($question['type'] ?? JobScreeningQuestion::TYPE_TEXT);

            if (! in_array($type, JobScreeningQuestion::TYPES, true)) {
                throw ValidationException::withMessages([
                    'questions.'.((string) $index).'.type' => ['Choose text, choice or yes/no.'],
                ]);
            }

            $options = $this->normalizeOptions($question['options'] ?? [], $type, (string) $index);

            $rows[] = [
                'prompt' => Str::limit($prompt, 200, ''),
                'type' => $type,
                'options' => $options === [] ? null : $options,
                'required' => (bool) ($question['required'] ?? true),
                'position' => $position++,
            ];
        }

        $posting->screeningQuestions()->delete();

        foreach ($rows as $row) {
            JobScreeningQuestion::query()->create(array_merge($row, [
                'job_posting_id' => $posting->id,
            ]));
        }

        return $this->forPosting($posting);
    }

    /**
     * Validate what the applicant sent and return rows ready to persist.
     *
     * @param  array<int, array<string, mixed>>  $answers
     * @return list<array{job_screening_question_id: int, prompt: string, type: string, answer: string}>
     */
    public function normalize(JobPosting $posting, array $answers): array
    {
        $questions = $this->forPosting($posting);

        if ($questions->isEmpty()) {
            return [];
        }

        $byId = $questions->keyBy('id');
        $provided = [];

        foreach ($answers as $index => $answer) {
            if (! is_array($answer)) {
                throw ValidationException::withMessages([
                    'answers.'.((string) $index) => ['Each answer needs a question and a value.'],
                ]);
            }

            $questionId = (int) ($answer['question_id'] ?? $answer['id'] ?? 0);
            $question = $byId->get($questionId);

            if ($question === null) {
                throw ValidationException::withMessages([
                    'answers.'.((string) $index) => ['This question is not part of the job posting.'],
                ]);
            }

            $provided[$questionId] = $this->castAnswer($question, $answer['value'] ?? null, (string) $index);
        }

        $rows = [];

        foreach ($questions as $question) {
            $answer = $provided[$question->id] ?? null;

            if ($answer === null || $answer === '') {
                if ($question->required) {
                    throw ValidationException::withMessages([
                        'answers' => ['Answer "'.$question->prompt.'" before you apply.'],
                    ]);
                }

                continue;
            }

            $rows[] = [
                'job_screening_question_id' => (int) $question->id,
                'prompt' => (string) $question->prompt,
                'type' => (string) $question->type,
                'answer' => Str::limit($answer, 500, ''),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{job_screening_question_id: int, prompt: string, type: string, answer: string}>  $rows
     */
    public function store(JobApplication $application, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        foreach ($rows as $row) {
            JobApplicationAnswer::query()->create(array_merge($row, [
                'job_application_id' => $application->id,
            ]));
        }

        JobApplicationEvent::query()->create([
            'job_application_id' => $application->id,
            'actor_id' => $application->user_id,
            'type' => JobApplicationEvent::TYPE_ANSWERED,
            'from_status' => null,
            'to_status' => null,
            'message' => count($rows).' screening answer'.(count($rows) === 1 ? '' : 's').' submitted.',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function payload(JobPosting $posting): array
    {
        return $this->forPosting($posting)
            ->map(fn (JobScreeningQuestion $question): array => [
                'id' => $question->id,
                'prompt' => $question->prompt,
                'type' => $question->type,
                'options' => array_values($question->options ?? []),
                'required' => (bool) $question->required,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: int, prompt: string, type: string, answer: ?string}>
     */
    public function answersPayload(JobApplication $application): array
    {
        return $application->answers
            ->map(fn (JobApplicationAnswer $answer): array => [
                'id' => (int) $answer->id,
                'question_id' => $answer->job_screening_question_id,
                'prompt' => $answer->prompt,
                'type' => $answer->type,
                'answer' => $answer->answer,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function normalizeOptions(mixed $options, string $type, string $index): array
    {
        if ($type === JobScreeningQuestion::TYPE_YES_NO) {
            return ['yes', 'no'];
        }

        if ($type !== JobScreeningQuestion::TYPE_CHOICE) {
            return [];
        }

        $clean = JobText::unique(is_array($options) ? $options : [], 10, 120);

        if (count($clean) < 2) {
            throw ValidationException::withMessages([
                'questions.'.$index.'.options' => ['A choice question needs at least two options.'],
            ]);
        }

        return $clean;
    }

    private function castAnswer(JobScreeningQuestion $question, mixed $value, string $index): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($question->type) {
            JobScreeningQuestion::TYPE_YES_NO => $this->castYesNo($value, $index),
            JobScreeningQuestion::TYPE_CHOICE => $this->castChoice($question, $value, $index),
            default => JobText::nullify($value),
        };
    }

    private function castYesNo(mixed $value, string $index): ?string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        $clean = Str::lower(trim((string) $value));

        if ($clean === '') {
            return null;
        }

        if (in_array($clean, ['1', 'true', 'y', 'yes'], true)) {
            return 'yes';
        }

        if (in_array($clean, ['0', 'false', 'n', 'no'], true)) {
            return 'no';
        }

        throw ValidationException::withMessages([
            'answers.'.$index => ['Answer yes or no.'],
        ]);
    }

    private function castChoice(JobScreeningQuestion $question, mixed $value, string $index): ?string
    {
        $clean = trim((string) $value);

        if ($clean === '') {
            return null;
        }

        foreach ($question->options ?? [] as $option) {
            if (Str::lower((string) $option) === Str::lower($clean)) {
                return (string) $option;
            }
        }

        throw ValidationException::withMessages([
            'answers.'.$index => ['Choose one of the given options.'],
        ]);
    }
}
