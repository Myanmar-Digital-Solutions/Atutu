<?php

namespace App\Modules\Suite\Support;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Desk\Models\Thread;
use App\Modules\Desk\Models\Ticket;
use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\HelpCenter\Models\Article;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Services\TagService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * The subjects the platform primitives can hang something on.
 *
 * A file, a tag, a custom field value and an automation rule all point at the
 * same pair of columns — a token from this list plus a row id. Keeping the token
 * a name rather than a class string is what lets the API accept `ticket` without
 * telling the caller which PHP class a ticket is, and it means a record can be
 * relabelled or moved between modules without rewriting every stored pointer.
 *
 * The registry also answers the two questions the apps used to each answer for
 * themselves: which app a subject belongs to, so an action clears that app's
 * role floor and not a guessed one; and which columns a rule may write, so an
 * automation can retag and reassign a ticket but cannot invent a column or reach
 * into a ledger amount.
 */
final class SuiteSubjects
{
    public const LEAD = 'lead';

    public const DEAL = 'deal';

    public const PARTY = 'party';

    public const DOCUMENT = 'document';

    public const PAYMENT = 'payment';

    public const TICKET = 'ticket';

    public const THREAD = 'thread';

    public const ARTICLE = 'article';

    public const GOLD_TICKET = 'gold_ticket';

    public const GOLD_PAWN = 'gold_pawn';

    /**
     * @var array<string, array{label: string, model: class-string<Model>, app: string, title: string, owner: string|null, writable: list<string>}>
     */
    private const SUBJECTS = [
        self::LEAD => [
            'label' => 'Lead',
            'model' => Lead::class,
            'app' => SuiteApps::CRM,
            'title' => 'name',
            'owner' => 'owner_member_id',
            'writable' => ['status', 'source'],
        ],
        self::DEAL => [
            'label' => 'Deal',
            'model' => Deal::class,
            'app' => SuiteApps::CRM,
            'title' => 'name',
            'owner' => 'owner_member_id',
            'writable' => ['status', 'probability', 'expected_close_on'],
        ],
        self::PARTY => [
            'label' => 'Contact',
            'model' => Party::class,
            'app' => SuiteApps::BOOKS,
            'title' => 'name',
            'owner' => null,
            'writable' => ['status'],
        ],
        self::DOCUMENT => [
            'label' => 'Document',
            'model' => Document::class,
            'app' => SuiteApps::BOOKS,
            'title' => 'number',
            'owner' => null,
            'writable' => ['status', 'due_at'],
        ],
        self::PAYMENT => [
            'label' => 'Payment',
            'model' => Payment::class,
            'app' => SuiteApps::BOOKS,
            'title' => 'number',
            'owner' => null,
            'writable' => ['status'],
        ],
        self::TICKET => [
            'label' => 'Ticket',
            'model' => Ticket::class,
            'app' => SuiteApps::DESK,
            'title' => 'subject',
            'owner' => 'assignee_member_id',
            'writable' => ['status', 'priority', 'channel'],
        ],
        self::THREAD => [
            'label' => 'Conversation entry',
            'model' => Thread::class,
            'app' => SuiteApps::DESK,
            'title' => 'body',
            'owner' => null,
            'writable' => [],
        ],
        self::ARTICLE => [
            'label' => 'Article',
            'model' => Article::class,
            'app' => SuiteApps::HELP_CENTER,
            'title' => 'title',
            'owner' => 'author_member_id',
            'writable' => ['status'],
        ],
        // A gold ticket and a pawn are both money records with a posted journal
        // behind them, so a rule may tag and reassign them but may never move
        // them to another status — that belongs to the counter, not to a trigger.
        self::GOLD_TICKET => [
            'label' => 'Gold ticket',
            'model' => GoldTicket::class,
            'app' => SuiteApps::GOLD_POS,
            'title' => 'number',
            'owner' => 'created_by',
            'writable' => [],
        ],
        self::GOLD_PAWN => [
            'label' => 'Pawn',
            'model' => Pawn::class,
            'app' => SuiteApps::GOLD_POS,
            'title' => 'number',
            'owner' => 'created_by',
            'writable' => [],
        ],
    ];

    /** @var array<string, list<string>> */
    private static array $columns = [];

    /**
     * @return list<string>
     */
    public static function tokens(): array
    {
        return array_keys(self::SUBJECTS);
    }

    /**
     * The validation rule every endpoint that takes a subject uses.
     */
    public static function rule(): string
    {
        return 'in:'.implode(',', self::tokens());
    }

    public static function has(string $token): bool
    {
        return isset(self::SUBJECTS[$token]);
    }

    /**
     * @return array{label: string, model: class-string<Model>, app: string, title: string, owner: string|null, writable: list<string>}
     */
    public static function subject(string $token): array
    {
        if (! self::has($token)) {
            throw new \InvalidArgumentException("Unknown suite subject [{$token}].");
        }

        return self::SUBJECTS[$token];
    }

    public static function label(string $token): string
    {
        return self::SUBJECTS[$token]['label'] ?? $token;
    }

    /**
     * The app whose role floor a change to this subject must clear.
     */
    public static function app(string $token): string
    {
        return self::SUBJECTS[$token]['app'] ?? SuiteApps::BOOKS;
    }

    /**
     * @return class-string<Model>|null
     */
    public static function model(string $token): ?string
    {
        return self::SUBJECTS[$token]['model'] ?? null;
    }

    /**
     * @return list<string>
     */
    public static function writable(string $token): array
    {
        return self::SUBJECTS[$token]['writable'] ?? [];
    }

    public static function ownerColumn(string $token): ?string
    {
        return self::SUBJECTS[$token]['owner'] ?? null;
    }

    /**
     * The real columns of a subject's table — the only names a filter, a sort or
     * a rule may use. Cached per request, because a list page checks them once
     * and the rule that fires on save checks them again.
     *
     * @return list<string>
     */
    public static function columns(string $token): array
    {
        if (isset(self::$columns[$token])) {
            return self::$columns[$token];
        }

        $model = self::model($token);

        if ($model === null) {
            return self::$columns[$token] = [];
        }

        $table = (new $model)->getTable();

        /** @var list<string> $columns */
        $columns = Schema::connection(BusinessSchema::connectionFor($table))->getColumnListing($table);

        return self::$columns[$token] = array_values(array_diff($columns, ['password', 'remember_token']));
    }

    /**
     * A subject row, fetched the only way the suite fetches anything: scoped to
     * the workspace first, so a foreign id answers 404 instead of leaking.
     */
    public static function find(SuiteWorkspace $workspace, string $token, int $id): ?Model
    {
        $model = self::model($token);

        if ($model === null) {
            return null;
        }

        return $model::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();
    }

    /**
     * As find(), but a missing or foreign row aborts rather than returning null.
     */
    public static function found(SuiteWorkspace $workspace, string $token, int $id): Model
    {
        $row = self::find($workspace, $token, $id);

        abort_if(
            $row === null,
            404,
            sprintf('No %s in this workspace to attach that to.', strtolower(self::label($token))),
        );

        return $row;
    }

    /**
     * The one-line name of a subject, for payloads and automation logs.
     */
    public static function title(Model $row, string $token): string
    {
        $column = self::SUBJECTS[$token]['title'];

        return mb_substr(trim((string) $row->getAttribute($column)), 0, 180);
    }

    /**
     * The values a condition can read: stored scalars only, so a JSON column or
     * a relation cannot be compared as if it were a word.
     *
     * @return array<string, mixed>
     */
    public static function facts(Model $row, ?SuiteWorkspace $workspace = null, ?string $token = null): array
    {
        $facts = [];

        foreach ($row->attributesToArray() as $key => $value) {
            if (is_array($value) || is_object($value)) {
                continue;
            }

            $facts[$key] = $value;
        }

        // A rule reads the answers the workspace invented too, so a condition on
        // a custom field means the same thing here as it does in a saved list.
        if ($workspace !== null && $token !== null) {
            foreach (app(CustomFieldService::class)->valuesFor($workspace, $token, (int) $row->getKey()) as $key => $value) {
                $facts[FilterGrammar::CUSTOM_PREFIX.$key] = $value;
            }

            // And the labels, spelled the way a filter asks for them.
            $facts[FilterGrammar::TAG_FIELD] = app(TagService::class)
                ->forSubject($workspace, $token, (int) $row->getKey())
                ->pluck('name')
                ->map(static fn ($name): string => (string) $name)
                ->values()
                ->all();
        }

        return $facts;
    }
}
