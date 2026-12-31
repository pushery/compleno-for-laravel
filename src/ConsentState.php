<?php

declare(strict_types=1);

namespace Compleno;

use Carbon\CarbonImmutable;
use Compleno\Cookie\ConsentPayload;
use InvalidArgumentException;

/**
 * Immutable, fail-closed view of a visitor's consent for server-side gating.
 * Built either from a verified cookie payload or, when there is none, from
 * `none()` — which grants nothing beyond the always-on essential categories.
 * `granted()` never returns true without a positive stored (or essential) grant.
 * A Global Privacy Control signal is recorded in `gpc()` and changes none of the grants.
 */
final readonly class ConsentState
{
    /**
     * @param  array<string, bool>  $categories  Stored non-essential grants.
     * @param  list<string>  $essentialCategories  Always-granted categories.
     */
    private function __construct(
        private bool $decided,
        private array $categories,
        private array $essentialCategories,
        private bool $refused,
        private ?int $ts,
        private ?string $materialHash,
        private bool $gpc,
    ) {}

    /**
     * @param  list<string>  $essentialCategories
     */
    public static function none(array $essentialCategories, bool $gpc = false): self
    {
        return new self(false, [], $essentialCategories, false, null, null, $gpc);
    }

    /**
     * @param  list<string>  $essentialCategories
     */
    public static function fromPayload(ConsentPayload $payload, array $essentialCategories, bool $gpc = false): self
    {
        // The cookie is meant to carry the non-essential categories only. One that writes an
        // essential key as well would otherwise reach categories() and all(), where
        // `essential: false` would contradict granted() and `essential: true` would turn
        // isEssentialOnly() false for a visitor who allowed nothing beyond the essential.
        $decided = array_diff_key($payload->categories, array_flip($essentialCategories));

        return new self(
            true,
            // Global Privacy Control is recorded, not binding, as it is in the Compleno loader: the
            // loader asks a visitor with the signal like any other and keeps the choice, so the
            // grants here follow the stored decision with or without it.
            $decided,
            $essentialCategories,
            $payload->refused,
            $payload->ts,
            $payload->materialHash,
            $gpc,
        );
    }

    /**
     * Whether the visitor allowed one category.
     *
     * One category only. PHP drops a surplus argument without a word, so a call that names a
     * second category would answer for the first alone. A second argument is refused instead,
     * here and in denied(); check each category with its own call to require several.
     */
    public function granted(string $category): bool
    {
        if (func_num_args() > 1) {
            throw $this->oneCategoryPerCheck('granted', $category);
        }

        if (in_array($category, $this->essentialCategories, true)) {
            return true;
        }

        return ($this->categories[$category] ?? false) === true;
    }

    public function denied(string $category): bool
    {
        if (func_num_args() > 1) {
            throw $this->oneCategoryPerCheck('denied', $category);
        }

        return ! $this->granted($category);
    }

    public function hasDecision(): bool
    {
        return $this->decided;
    }

    public function refused(): bool
    {
        return $this->refused;
    }

    /**
     * Whether the request carried `Sec-GPC: 1`. The signal is recorded, not binding: the grants
     * follow the stored decision either way, and an application that honors the signal reads it
     * here.
     */
    public function gpc(): bool
    {
        return $this->gpc;
    }

    public function materialHash(): ?string
    {
        return $this->materialHash;
    }

    /**
     * When the decision was made, in UTC.
     *
     * The zone is named rather than left to Carbon. Without one, Carbon 2 answers in the default
     * time zone, which Laravel sets from `app.timezone`, and Carbon 3 answers in UTC. This package
     * supports both majors, and the instant and its `toArray()` string are the same on either.
     */
    public function decidedAt(): ?CarbonImmutable
    {
        return $this->ts === null ? null : CarbonImmutable::createFromTimestampMs($this->ts, 'UTC');
    }

    public function isEssentialOnly(): bool
    {
        return ! in_array(true, $this->categories, true);
    }

    /**
     * The non-essential categories as decided.
     *
     * @return array<string, bool>
     */
    public function categories(): array
    {
        return $this->categories;
    }

    /**
     * Every known category with its effective grant (essential always on).
     *
     * @return array<string, bool>
     */
    public function all(): array
    {
        $all = [];

        // The essentials lead the map, always granted. The decided categories never carry one
        // of them, since fromPayload() drops them, so the loop below cannot turn one off.
        foreach ($this->essentialCategories as $category) {
            $all[$category] = true;
        }

        foreach ($this->categories as $category => $granted) {
            $all[$category] = $granted;
        }

        return $all;
    }

    /**
     * @return array{has_decision: bool, granted: array<string, bool>, refused: bool, material_hash: string|null, decided_at: string|null, gpc: bool}
     */
    public function toArray(): array
    {
        return [
            'has_decision' => $this->decided,
            'granted' => $this->all(),
            'refused' => $this->refused,
            'material_hash' => $this->materialHash,
            'decided_at' => $this->decidedAt()?->toIso8601String(),
            'gpc' => $this->gpc,
        ];
    }

    private function oneCategoryPerCheck(string $method, string $category): InvalidArgumentException
    {
        return new InvalidArgumentException(
            $method.'() checks one category, and '.$category.' is the only one this call would check. '
            .'Call '.$method.'() once per category to check several.'
        );
    }
}
