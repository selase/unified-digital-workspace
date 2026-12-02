<?php

declare(strict_types=1);

namespace App\Modules\Payroll\RulePacks;

use InvalidArgumentException;

/** The rule packs available to pay groups. A country pack is added by registering it here. */
final class RulePackRegistry
{
    /** @var array<string, RulePack> */
    private array $packs = [];

    public function __construct()
    {
        foreach ([new ManualRulePack, new ExportOnlyRulePack, new GhanaRulePack, new CustomRulePack] as $pack) {
            $this->register($pack);
        }
    }

    public function register(RulePack $pack): void
    {
        $this->packs[$pack->key()] = $pack;
    }

    public function get(string $key): RulePack
    {
        return $this->packs[$key] ?? throw new InvalidArgumentException("Unknown payroll rule pack [{$key}].");
    }

    /** @return array<string, string> */
    public function options(): array
    {
        return array_map(fn (RulePack $pack): string => $pack->label(), $this->packs);
    }

    /** @return array<string, string> */
    public function descriptions(): array
    {
        return array_map(fn (RulePack $pack): string => $pack->description(), $this->packs);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->packs);
    }
}
