<?php

declare(strict_types=1);

namespace webhubworks\backup\services\sanitize;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Facades\Fields;
use Illuminate\Support\Facades\Hash;

/**
 * Facts about the running Craft install that the sanitize rules depend on.
 */
class CraftSchema
{
    public function useEmailAsUsername(): bool
    {
        return Cms::config()->users->useEmailAsUsername;
    }

    public function hashPassword(string $password): string
    {
        return Hash::make($password);
    }

    /**
     * Resolves field handles to the layout element UIDs that key
     * `elements_sites.content`. One handle can map to many UIDs: the same field
     * in several layouts, or another field that a layout gives this handle.
     *
     * @param  array<string, mixed>  $rulesByHandle
     * @return array{rules: array<string, mixed>, unknown: list<string>}
     */
    public function fieldRulesByUid(array $rulesByHandle): array
    {
        if ($rulesByHandle === []) {
            return ['rules' => [], 'unknown' => []];
        }

        $rules = [];
        $found = [];
        foreach (Fields::getAllLayouts() as $layout) {
            foreach ($layout->getCustomFieldElements() as $element) {
                $handle = $element->attribute();
                if (array_key_exists($handle, $rulesByHandle)) {
                    $rules[$element->uid] = $rulesByHandle[$handle];
                    $found[$handle] = true;
                }
            }
        }

        return [
            'rules' => $rules,
            'unknown' => array_values(array_diff(array_keys($rulesByHandle), array_keys($found))),
        ];
    }
}
