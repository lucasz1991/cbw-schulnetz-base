<?php

namespace App\Services\ApiUvs;

use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VerifiedTutorLinks
{
    /** @return array<string, string> Additional UVS person ID => confirmed anchor ID */
    public static function configured(): array
    {
        $links = config('api_sync.verified_tutor_links');
        if (! is_array($links)) {
            return [];
        }

        return array_filter($links, static fn ($anchor, $alias) =>
            is_string($anchor) && is_string($alias) && $anchor !== $alias
            && preg_match('/\A[0-9]+-[0-9]+\z/', $anchor)
            && preg_match('/\A[0-9]+-[0-9]+\z/', $alias)
            && ! array_key_exists($anchor, $links), ARRAY_FILTER_USE_BOTH);
    }

    /** @return Collection<int, Person> */
    public function sync(User $user, ApiUvsService $api): Collection
    {
        $linked = collect();
        $links = self::configured();
        if ($links === [] || $user->role !== 'tutor' || ! $user->status) {
            return $linked;
        }

        $anchors = $user->persons()->where('role', 'tutor')->pluck('person_id')->all();
        foreach ($links as $alias => $anchor) {
            if (! in_array($anchor, $anchors, true)) {
                continue;
            }

            $owner = Person::withTrashed()->where('person_id', $alias)->value('user_id');
            if ($owner !== null) {
                if ((int) $owner !== (int) $user->id) {
                    Log::warning('Bestätigte UVS-Dozentenperson gehört bereits zu einem anderen Konto.', ['user_id' => $user->id]);
                }
                continue;
            }

            $status = $api->getPersonStatus($alias);
            $data = data_get($status, 'data.data');
            if (($status['ok'] ?? false) !== true || data_get($data, 'person_id') !== $alias
                || ! filter_var(data_get($data, 'is_tutor'), FILTER_VALIDATE_BOOL)
                || trim((string) data_get($data, 'mitarbeiter_id')) === '') {
                Log::warning('UVS-Dozentenverknüpfung konnte die zusätzliche Personen-ID nicht bestätigen.', ['user_id' => $user->id]);
                continue;
            }

            $response = $api->getTutorProgramDataByPersonId($alias);
            $tutor = data_get($response, 'data.data.tutor');
            if (($response['ok'] ?? false) !== true || data_get($tutor, 'person_id') !== $alias
                || ! is_array(data_get($response, 'data.data.courses'))) {
                continue;
            }

            $person = DB::transaction(function () use ($user, $anchor, $alias, $tutor): ?Person {
                $account = User::query()->lockForUpdate()->find($user->id);
                if (! $account?->status || $account->role !== 'tutor'
                    || ! $account->persons()->where('person_id', $anchor)->where('role', 'tutor')->lockForUpdate()->first(['id'])) {
                    return null;
                }

                $person = Person::withoutEvents(fn () => Person::withTrashed()
                    ->where('person_id', $alias)->lockForUpdate()->first());

                if ($person?->user_id !== null) {
                    return null;
                }

                [$institute, $number] = explode('-', $alias, 2);
                $person ??= new Person([
                    'person_id' => $alias, 'institut_id' => $institute, 'person_nr' => $number,
                    'vorname' => (string) ($tutor['vorname'] ?? ''), 'nachname' => (string) ($tutor['nachname'] ?? ''),
                ]);
                $person->user_id = $account->id;
                $person->role = 'tutor';
                $person->saveQuietly();

                return $person;
            }, 3);

            if ($person) {
                $linked->push($person);
                Log::info('Bestätigte UVS-Dozentenperson automatisch verknüpft.', ['user_id' => $user->id, 'person_id' => $person->id]);
            }
        }

        return $linked;
    }
}
