<?php

declare(strict_types=1);

/**
 * Helpers shared by tools/snapshot-signatures.php, tools/check-signatures.php and
 * the SignatureCompatibilityTest: they describe the public signature of every
 * generated Bot API method and detect changes that would break existing callers.
 *
 * Why this exists: the generated methods are regenerated from the Telegram spec,
 * and the spec can reorder fields or change their requirements between Bot API
 * versions (e.g. 10.5.0 made chat_id optional). A caller using positional
 * arguments would then silently pass values to the wrong parameters.
 */

use Bazzastyle\BazzaBot\Http\GeneratedMethods;

/**
 * Describes the signature of every method of the GeneratedMethods trait.
 *
 * @return array<string, array{params: array<int, array{name: string, types: array<int, string>, optional: bool}>, return: array<int, string>}>
 *         keyed by method name, sorted by name.
 */
function snapshotGeneratedMethods(): array
{
    $snapshot = [];
    foreach ((new ReflectionClass(GeneratedMethods::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $params = [];
        foreach ($method->getParameters() as $parameter) {
            $params[] = [
                'name' => $parameter->getName(),
                'types' => signatureTypeNames($parameter->getType()),
                'optional' => $parameter->isOptional(),
            ];
        }

        $snapshot[$method->getName()] = [
            'params' => $params,
            'return' => signatureTypeNames($method->getReturnType()),
        ];
    }

    ksort($snapshot);

    return $snapshot;
}

/**
 * Lists the member types of a type declaration, sorted, with "null" for nullable ones.
 *
 * @param ReflectionType|null $type Declared type; null (undeclared) is reported as "mixed".
 * @return array<int, string>
 */
function signatureTypeNames(?ReflectionType $type): array
{
    if ($type === null) {
        return ['mixed'];
    }

    $names = [];
    if ($type instanceof ReflectionNamedType) {
        $names[] = $type->getName();
        if ($type->allowsNull() && $type->getName() !== 'mixed' && $type->getName() !== 'null') {
            $names[] = 'null';
        }
    } elseif ($type instanceof ReflectionUnionType) {
        foreach ($type->getTypes() as $member) {
            $names[] = $member->getName();
        }
    } else {
        $names[] = (string) $type;
    }

    $names = array_values(array_unique($names));
    sort($names);

    return $names;
}

/**
 * Compares the current signatures with a recorded baseline and lists every change
 * that can break an existing caller. Compatible changes are not reported: new
 * methods, new optional parameters appended at the end, a required parameter
 * becoming optional, and a parameter type that only becomes wider.
 *
 * @param array<string, array{params: array<int, array{name: string, types: array<int, string>, optional: bool}>, return: array<int, string>}> $baseline
 * @param array<string, array{params: array<int, array{name: string, types: array<int, string>, optional: bool}>, return: array<int, string>}> $current
 * @return array<int, string> Human-readable descriptions; empty when nothing breaks.
 */
function findBreakingChanges(array $baseline, array $current): array
{
    $problems = [];

    foreach ($baseline as $method => $old) {
        if (!isset($current[$method])) {
            $problems[] = "{$method}(): method removed";
            continue;
        }

        $new = $current[$method];

        if ($old['return'] !== $new['return']) {
            $problems[] = sprintf(
                '%s(): return type changed from %s to %s',
                $method,
                implode('|', $old['return']),
                implode('|', $new['return']),
            );
        }

        foreach ($old['params'] as $position => $oldParam) {
            $newParam = $new['params'][$position] ?? null;

            if ($newParam === null) {
                $problems[] = "{$method}(): parameter \${$oldParam['name']} (position {$position}) removed";
                continue;
            }

            if ($newParam['name'] !== $oldParam['name']) {
                $problems[] = sprintf(
                    '%s(): position %d changed from $%s to $%s (positional callers break)',
                    $method,
                    $position,
                    $oldParam['name'],
                    $newParam['name'],
                );
                continue;
            }

            if ($oldParam['optional'] && !$newParam['optional']) {
                $problems[] = "{$method}(): parameter \${$oldParam['name']} became required";
            }

            $narrowed = array_diff($oldParam['types'], $newParam['types']);
            if ($narrowed !== []) {
                $problems[] = sprintf(
                    '%s(): parameter $%s no longer accepts %s',
                    $method,
                    $oldParam['name'],
                    implode(', ', $narrowed),
                );
            }
        }

        foreach (array_slice($new['params'], count($old['params'])) as $extra) {
            if (!$extra['optional']) {
                $problems[] = "{$method}(): new required parameter \${$extra['name']}";
            }
        }
    }

    return $problems;
}

/**
 * Returns the path of the recorded baseline used by the compatibility check.
 *
 * @return string Absolute path of tests/Fixtures/method-signatures.json.
 */
function signatureBaselinePath(): string
{
    return __DIR__ . '/../../tests/Fixtures/method-signatures.json';
}
