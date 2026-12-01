<?php

namespace App\Notifications;

use Illuminate\Support\Collection;

final class ScenarioRouting
{
    public function selectChannels(array $first, array $every, ?object $recipient, Collection $available, array $metadata, ?callable $allowsDestination = null): array
    {
        $chosen = [];
        foreach ($first as $rule) {
            if ($rule['isActive'] && $available->has($rule['channel']) && $this->matches($rule, $recipient)
                && ($destination = $this->destination($metadata, $recipient, $rule, $available->get($rule['channel']))) !== null
                && ($allowsDestination === null || $allowsDestination($available->get($rule['channel']), $destination))) {
                $chosen[$rule['channel']] = $rule;
                break;
            }
        }

        foreach ($every as $rule) {
            if ($rule['isActive'] && $available->has($rule['channel']) && $this->matches($rule, $recipient)) {
                $code = $rule['channel'];
                if ($allowsDestination !== null) {
                    $destination = $this->destination($metadata, $recipient, $rule, $available->get($code));
                    if ($destination === null || ! $allowsDestination($available->get($code), $destination)) {
                        continue;
                    }
                } elseif (isset($chosen[$code]) && $this->destination($metadata, $recipient, $rule, $available->get($code)) === null) {
                    continue;
                }
                $chosen[$code] = $rule;
            }
        }

        return $chosen;
    }

    private function matches(array $rule, ?object $recipient): bool
    {
        foreach ($rule['fieldsConditions'] ?? [] as $condition => $fields) {
            foreach ($fields as $field) {
                $value = $recipient?->{$field};
                $matches = match ($condition) {
                    'notNone' => (bool) $value,
                    'equalTrue' => $value === true,
                    'equalFalse' => $value === false,
                    default => false,
                };
                if (! $matches) {
                    return false;
                }
            }
        }

        return true;
    }

    public function destination(array $metadata, ?object $recipient, array $rule, string $sender): ?string
    {
        $path = $rule['destinationFieldPath'] ?? '';
        $field = $rule['destinationField'] ?? (is_string($sender) ? ProviderKind::tryFrom($sender)?->destinationField() : null) ?? '';
        $value = $recipient?->{$field};
        if ($path !== '') {
            $value = $metadata;
            foreach (explode('.', $path) as $segment) {
                $value = is_array($value) ? ($value[$segment] ?? null) : null;
            }
        }

        if ((! is_string($value) && ! is_int($value)) || trim((string) $value) === '' || mb_strlen((string) $value) > 200) {
            return null;
        }

        return (string) $value;
    }
}
