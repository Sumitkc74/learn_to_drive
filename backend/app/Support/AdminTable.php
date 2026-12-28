<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminTable
{
    public static function paginate(
        Builder $query,
        Request $request,
        array $searchable,
        array $sortable,
        array $filters = []
    ) {
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);

        if ($search !== '') {
            $like = SearchLike::operator($query);
            $query->where(function (Builder $builder) use ($search, $searchable, $like) {
                foreach ($searchable as $index => $column) {
                    $method = $index === 0 ? 'where' : 'orWhere';
                    $builder->{$method}($column, $like, '%' . $search . '%');
                }
                // A search term that could be a record ID also matches
                // the ID exactly, so an admin can jump straight to a
                // record by its ID. The column is qualified with the
                // model's table so the condition stays unambiguous if
                // the query joins other tables. The term must fit the
                // key type first: premium payments have UUID ids, and
                // comparing a numeric term (e.g. searching "500")
                // against a Postgres uuid column is a hard SQL error
                // (invalid input syntax for type uuid), not just no
                // match — SQLite silently tolerated it, so only the
                // Postgres CI job caught it.
                $model = $builder->getModel();
                $idSearch = $model->getIncrementing()
                    ? ctype_digit($search)
                    : Str::isUuid($search);
                if ($idSearch) {
                    $builder->orWhere($model->getTable().'.id', $search);
                }
            });
        }

        foreach ($filters as $parameter => $settings) {
            $value = $request->query($parameter);
            $allowed = $settings['allowed'] ?? [];

            if ($value !== null && in_array($value, $allowed, true)) {
                if (isset($settings['apply']) && is_callable($settings['apply'])) {
                    $settings['apply']($query, $value);
                } else {
                    $query->where($settings['column'] ?? $parameter, $value);
                }
            }
        }

        $sort = (string) $request->query('sort', 'created_at');
        $sort = in_array($sort, $sortable, true) ? $sort : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';
        $perPage = (int) $request->query('per_page', 10);
        $perPage = in_array($perPage, [10, 25, 50], true) ? $perPage : 10;

        return $query->orderBy($sort, $direction)->paginate($perPage)->withQueryString();
    }
}
