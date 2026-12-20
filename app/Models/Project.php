<?php

namespace App\Models;

use App\Discussion\Values\AttributeVisibility;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\HasTags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Collection;

class Project extends Model
{
    use HasFactory, HasPublicUuid, HasTags;

    protected $fillable = [
        'title', 'description', 'user_id',
        'model', 'pipeline', 'turn_budget', 'seed', 'run_config',
        'long_term_memory', 'summarized_until_message_id',
        'summarize_threshold', 'summarize_oldest',
    ];

    protected $casts = [
        'run_config' => 'array',
    ];

    public const MAX_CONTRIBUTING_EXPERTS = 4;

    /** Per-instance cache for contributingExperts() (hit several times per turn). */
    private ?Collection $cachedContributingExperts = null;

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** The attributes this project has a visibility row for; the level is `pivot->visibility`. */
    public function attributeVisibilityRows(): BelongsToMany
    {
        return $this->belongsToMany(PersonaAttribute::class, 'project_attribute_visibility')
            ->withPivot('visibility')
            ->ordered();
    }

    /**
     * What the prompts reveal of every defined attribute, by attribute id -- the one
     * place that turns the rows into levels. An attribute without a row reads `none`,
     * so a definition added later is hidden in the projects that already exist.
     *
     * At most two queries (the definitions, this project's rows); a caller that
     * resolves many projects passes the definitions once and eager-loads the
     * `attributeVisibilityRows` relation, and then pays nothing per project.
     *
     * @param  Collection<int, PersonaAttribute>|null  $definitions  every definition, in order
     * @return array<int, AttributeVisibility>
     */
    public function attributeVisibilities(?Collection $definitions = null): array
    {
        $definitions ??= PersonaAttribute::ordered()->get();
        $rows = $this->relationLoaded('attributeVisibilityRows') ? $this->attributeVisibilityRows : $this->attributeVisibilityRows()->get();
        $stored = $rows->mapWithKeys(fn (PersonaAttribute $attribute) => [
            $attribute->id => AttributeVisibility::tryFrom((string) $attribute->pivot->visibility) ?? AttributeVisibility::default(),
        ]);

        return $definitions
            ->mapWithKeys(fn (PersonaAttribute $definition) => [$definition->id => $stored->get($definition->id, AttributeVisibility::default())])
            ->all();
    }

    /**
     * Writes the levels for the attributes that appear as keys; others stay as
     * they are, unknown ids are ignored. Values may be enum cases or their strings.
     *
     * @param  array<int|string, AttributeVisibility|string>  $levelsByAttributeId
     */
    public function setAttributeVisibilities(array $levelsByAttributeId): void
    {
        $known = PersonaAttribute::whereKey(array_keys($levelsByAttributeId))->pluck('id');
        $sync = [];

        foreach ($known as $id) {
            $level = $levelsByAttributeId[$id];
            $sync[$id] = ['visibility' => ($level instanceof AttributeVisibility ? $level : AttributeVisibility::from($level))->value];
        }

        $this->attributeVisibilityRows()->syncWithoutDetaching($sync);
        $this->unsetRelation('attributeVisibilityRows');
    }

    /** What a new project reveals: the role to everyone, every other attribute nothing. */
    public static function defaultAttributeVisibilities(): array
    {
        return PersonaAttribute::ordered()->get()
            ->mapWithKeys(fn (PersonaAttribute $attribute) => [
                $attribute->id => $attribute->isRole() ? AttributeVisibility::All : AttributeVisibility::None,
            ])
            ->all();
    }

    public function summaries(): HasMany
    {
        return $this->hasMany(Summary::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function experts(): MorphToMany
    {
        return $this->morphedByMany(Expert::class, 'contributor', 'project_contributors')
            ->withPivot('seat')
            ->orderBy('project_contributors.seat')
            ->orderBy('experts.id');
    }

    public function users(): MorphToMany
    {
        return $this->morphedByMany(User::class, 'contributor', 'project_contributors')
            ->withPivot('project_group_id');
    }

    /**
     * Into which of this user's sidebar groups they filed this project, or null
     * for the ungrouped list. Read from that user's own pivot row, so the same
     * project answers differently for everyone who reads it.
     */
    public function groupIdFor(User $user): ?int
    {
        $groupId = $this->users()->whereKey($user->id)->first()?->pivot->project_group_id;

        return $groupId === null ? null : (int) $groupId;
    }

    /** Writes the filing on this user's own pivot row; null empties the drawer. */
    public function fileInGroupFor(User $user, ?int $groupId): void
    {
        $this->users()->updateExistingPivot($user->id, ['project_group_id' => $groupId]);
    }

    /**
     * The description is the topic every prompt carries; without one the
     * agents would have nothing to discuss (TurnRunner throws MissingTopic).
     */
    public function hasTopic(): bool
    {
        return trim((string) $this->description) !== '';
    }

    public function isOwner(User $user): bool
    {
        return $this->user_id === $user->id;
    }

    public function isPersistent(): bool
    {
        return $this->experts()->count() > 0 || $this->users()->count() > 1;
    }

    public function addContributingExpert(Expert $expert): void
    {
        if ($this->experts()->whereKey($expert->id)->exists()) {
            return;
        }

        $this->experts()->attach($expert->id, ['seat' => $this->nextSeat()]);
        $this->cachedContributingExperts = null;
    }

    public function removeContributingExpert(Expert $expert): void
    {
        $this->experts()->detach($expert->id);
        $this->cachedContributingExperts = null;
    }

    private function nextSeat(): int
    {
        return (int) $this->experts()->max('project_contributors.seat') + 1;
    }

    public function contributingExperts(): Collection
    {
        return $this->cachedContributingExperts ??= $this->experts()->get();
    }

    public function canAddExpert(): bool
    {
        return $this->experts()->count() < self::MAX_CONTRIBUTING_EXPERTS;
    }

    /**
     * A contributing expert's token in this run's prompts and structured answers:
     * "S" and its seat ("S2"). The seat is drawn by the planner, so unlike the
     * database id the token says nothing about when a persona was created. Null
     * for an expert without a seat here (one who spoke and then left the run).
     */
    public function promptIdOf(Expert $expert): ?string
    {
        $seat = $this->contributingExperts()->firstWhere('id', $expert->id)?->pivot?->seat;

        return $seat === null ? null : self::seatToken($seat);
    }

    /** The token format itself, for a reader that knows the seat but holds no project (the study export). */
    public static function seatToken(int $seat): string
    {
        return 'S'.$seat;
    }

    /**
     * Every contributing expert's token, token => expert id: what a stored
     * selection keeps, since "S1" means something only within its run.
     *
     * @return array<string, int>
     */
    public function promptIds(): array
    {
        return $this->contributingExperts()
            ->sortBy('pivot.seat')
            ->mapWithKeys(fn (Expert $expert) => [self::seatToken($expert->pivot->seat) => $expert->id])
            ->all();
    }

    /**
     * Resolve a prompt token ("S2"/"U3") back to its contributor — the single,
     * project-scoped entry point for turning a token the LLM returned into a model.
     * Experts resolve by seat among the contributing experts; users against the
     * project's participants (including the owner). Unknown/malformed tokens yield null.
     */
    public function contributorByPromptId(?string $token): Expert|User|null
    {
        if (! is_string($token) || ! preg_match('/^([SU])(\d+)$/', trim($token), $m)) {
            return null;
        }

        $number = (int) $m[2];

        if ($m[1] === 'S') {
            return $this->contributingExperts()->first(fn (Expert $expert) => (int) $expert->pivot->seat === $number);
        }

        return $this->users()->whereKey($number)->first()
            ?? ($this->owner?->id === $number ? $this->owner : null);
    }

    public function addContributingUser(User $user): void
    {
        $this->users()->syncWithoutDetaching($user->id);
    }

    public function removeContributingUser(User $user): void
    {
        $this->users()->detach($user->id);
    }

    public function contributingUsers(): Collection
    {
        return $this->users()->get();
    }

    public function hasContributor(User $user): bool
    {
        return $this->isOwner($user) || $this->users()->whereKey($user->id)->exists();
    }

    protected static function booted(): void
    {
        static::creating(function (Project $project): void {
            $project->pipeline ??= config('discussion.default_pipeline');
            $project->model ??= config('ai.default_model');
            $project->seed ??= random_int(1, 2_000_000_000);
        });

        // The two rules of a started run (run_config is set with its first turn); the form checks the topic first only to name the field.
        static::updating(function (Project $project): void {
            if ($project->getOriginal('run_config') === null) {
                return;
            }

            if ($project->isDirty('description')) {
                throw ProjectLocked::for($project);
            }

            $project->noteRunConfigChanges();
        });
    }

    /**
     * run_config describes the run as of its first turn. Pipeline, model and the two
     * summarization numbers all stay editable, so a change mid-run would make that
     * snapshot claim a condition that no longer holds: append one entry per change
     * instead, naming the turn it took effect after. Called from the updating hook,
     * before the new values are written.
     *
     * The summarization numbers are the ones that truly depend on this entry. The
     * model leaves a trail in prompt_logs.config on every single call and the
     * mechanism in job_logs.selection on every turn, so a switch of either can be
     * reconstructed from the data alone — these two appear nowhere else.
     *
     * The numbers are compared as effective values (the accessors fall back to the
     * configured default), so filling a null column with the value it already had
     * is not a change of condition and records nothing.
     *
     * after_turn is the highest turn index that exists when the change is saved. A
     * turn still running may pick the new values up, so read it as "from this turn
     * onwards", not "strictly after it".
     */
    private function noteRunConfigChanges(): void
    {
        if ($this->isDirty('run_config')) {
            return;
        }

        $fields = [
            'pipeline' => [$this->getOriginal('pipeline'), $this->pipeline],
            'model' => [$this->getOriginal('model'), $this->model],
            'summarize_threshold' => [
                self::effective($this->getOriginal('summarize_threshold'), 'summarize_threshold'),
                $this->summarizeThreshold(),
            ],
            'summarize_oldest' => [
                self::effective($this->getOriginal('summarize_oldest'), 'summarize_oldest'),
                $this->summarizeOldest(),
            ],
        ];

        $changed = array_filter($fields, fn (array $pair) => $pair[0] !== $pair[1]);

        if ($changed === []) {
            return;
        }

        $afterTurn = (int) JobLog::where('project_id', $this->id)->max('turn_index');
        $snapshot = $this->run_config;

        foreach ($changed as $field => [$from, $to]) {
            $snapshot['changes'][] = [
                'after_turn' => $afterTurn,
                'field' => $field,
                'from' => $from,
                'to' => $to,
            ];
        }

        $this->run_config = $snapshot;
    }

    public function addMessage(string $content, Expert|User|null $sender = null): Message
    {
        return $this->messages()->forceCreate([
            'content' => $content,
            'expert_id' => $sender instanceof Expert ? $sender->id : null,
            'user_id' => $sender instanceof User ? $sender->id : null,
        ]);
    }

    /** Messages from participants (expert or user), excluding system/assistant. */
    public function participantMessages(): HasMany
    {
        return $this->messages()->where(function ($q) {
            $q->whereNotNull('expert_id')->orWhereNotNull('user_id');
        });
    }

    public function latestParticipantMessage(): ?Message
    {
        return $this->participantMessages()->latest('id')->first();
    }

    /**
     * How many unsummarized messages must pile up before Summarize folds (x).
     * The single place the config fallback lives — the stage and the run_config
     * snapshot both read the effective value from here.
     */
    public function summarizeThreshold(): int
    {
        return self::effective($this->summarize_threshold, 'summarize_threshold');
    }

    /** How many of the oldest unsummarized messages a fold compresses (y, < x). */
    public function summarizeOldest(): int
    {
        return self::effective($this->summarize_oldest, 'summarize_oldest');
    }

    /** A summarize setting, or the discussion config default when the project has none. */
    private static function effective(mixed $value, string $key): int
    {
        return (int) ($value ?? config("discussion.{$key}"));
    }

    /** The projects this user may read — ProjectPolicy::view() (owner or contributor) as a query. */
    public function scopeAccessibleBy(Builder $query, User $user): void
    {
        $query->where(fn (Builder $q) => $q
            ->where('user_id', $user->id)
            ->orWhereHas('users', fn (Builder $users) => $users->whereKey($user->id)));
    }
}
