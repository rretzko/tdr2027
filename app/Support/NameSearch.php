<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Word-by-word search for names and the like. The search text is split on
 * whitespace and every word must appear (case-insensitive, anywhere) in at
 * least one of the searched fields, so "Eve Raisch" finds "Eve Faith Raisch"
 * and word order doesn't matter. Matching the full name as one substring
 * would miss first+last searches for anyone with a middle name.
 */
final class NameSearch
{
    /**
     * @return list<string>
     */
    public static function terms(string $search): array
    {
        $terms = preg_split('/\s+/u', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY);

        return $terms === false ? [] : $terms;
    }

    /**
     * True when every word of $search appears in at least one haystack. An
     * empty search matches everything.
     *
     * @param  list<string|null>  $haystacks
     */
    public static function matches(string $search, array $haystacks): bool
    {
        $haystacks = array_map(fn (?string $value): string => mb_strtolower((string) $value), $haystacks);

        foreach (self::terms($search) as $term) {
            $found = false;

            foreach ($haystacks as $haystack) {
                if (str_contains($haystack, $term)) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /**
     * A user's searchable name parts.
     *
     * @return list<string|null>
     */
    public static function userFields(?User $user): array
    {
        return $user === null ? [] : [$user->first_name, $user->middle_name, $user->last_name];
    }

    /**
     * Constrains a users query so every word of $search appears in the first,
     * middle or last name. Use inside whereHas('...user', ...), where the
     * builder is typed loosely as the nested relation's model.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function constrainUserQuery(Builder $query, string $search): void
    {
        foreach (self::terms($search) as $term) {
            $like = '%'.addcslashes($term, '\\%_').'%';

            $query->where(fn (Builder $q) => $q
                ->where('first_name', 'like', $like)
                ->orWhere('middle_name', 'like', $like)
                ->orWhere('last_name', 'like', $like));
        }
    }
}
