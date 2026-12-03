<?php

namespace App\Http\Controllers;

use App\Models\JobSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use App\Exports\ReportExport;
use Maatwebsite\Excel\Facades\Excel;

class JobReports extends Controller
{
    private function isSafeQuery(string $query): bool
    {
        $forbidden = ['insert', 'update', 'delete', 'drop', 'truncate', 'alter', 'grant', 'create'];

        foreach ($forbidden as $keyword) {
            if (preg_match('/\b' . $keyword . '\b/i', $query)) {
                return false;
            }
        }

        return true;
    }

    private function resolveParamBindings(array $paramsSchema): array
    {
        $typeRules = [
            'date' => 'date',
        ];

        $rules = [];
        foreach ($paramsSchema as $p) {
            $rules['params.' . $p['name']] = ['nullable', $typeRules[$p['type']] ?? 'string'];
        }

        request()->validate($rules);

        return array_map(
            fn ($p) => request()->input('params.' . $p['name']),
            $paramsSchema
        );
    }

    private function get_data(string $id = null, object $reports = null)
    {
        $data = [];
        $report = [];

        if ($id) {

            // Recupero lo schema json con il valore per generare la query corretta
            $report = (clone $reports)->where('id', $id)
                ->first();

            // Recupero i campi della query per poter ricercare
            foreach (json_decode($report->schema)->table as $d_field) {
                $fields_search_array[] = $d_field->field;
            }

            // Se esiste la query manuale usala
            if (isset($report->query)) {

                if (!$this->isSafeQuery($report->query)) {
                    abort(403, 'Query non consentita');
                }

                $paramsSchema = json_decode($report->schema, true)['params'] ?? [];

                $data = DB::query()->fromSub("({$report->query})", 'main_result');

                if ($paramsSchema) {
                    $data->addBinding($this->resolveParamBindings($paramsSchema), 'from');
                }

                // Filtro RICERCA
                if (request('s')) {
                    $words = preg_split('/\s+/', trim(request('s')), -1, PREG_SPLIT_NO_EMPTY);
                    foreach ($words as $word) {
                        $data->where(function ($q) use ($fields_search_array, $word) {

                            foreach ($fields_search_array as $field) {
                                $q->orWhere($field, 'like', '%' . $word . '%');
                            }

                        });
                    }
                }

                // Filtro ORDINAMENTO
                if (request('orderby') && request('ordertype')) {
                    $data->orderby(request('orderby'), strtoupper(request('ordertype')));
                }

                try {
                    $data = $data->get();
                } catch (\Illuminate\Database\QueryException $e) {
                    abort(500, 'Errore nella query del report: verifica che il numero di "?" nella query corrisponda ai Parametri dichiarati.');
                }

            } else {

                $customers = \App\Models\Customer::query()
                    ->leftJoin(
                        'customers_mod_jobs',
                        'customers.id',
                        '=',
                        'customers_mod_jobs.customer_id'
                    );

                // Genero la query in base al filtro impostato dallo schema json
                foreach (json_decode($report->schema, true)['filter'] as $q) {

                    if (substr($q['field'], 0, strlen('mod_jobs')) == 'mod_jobs') {

                        $queryField = "JSON_UNQUOTE(JSON_EXTRACT(customers_mod_jobs.values, '$." . $q['field'] . "'))";

                    } else {

                        $queryField = $q['field'];
                    }

                    $value = $q['value'] ?? null;

                    // Operatori senza binding (IS NULL, IS NOT NULL)
                    $noBindingOperators = ['IS NULL', 'IS NOT NULL'];

                    // Se il valore contiene () è una funzione SQL, usala come raw
                    $isRawValue = $value && str_contains($value, '(');

                    if (in_array(strtoupper($q['operator']), $noBindingOperators)) {
                        $queryCondition = [$queryField . " " . $q['operator'], []];
                    } elseif ($isRawValue) {
                        $queryCondition = [$queryField . " " . $q['operator'] . " " . $value, []];
                    } else {
                        $queryCondition = [
                            $queryField . " " . $q['operator'] . " ?",
                            $q['operator'] == 'like' ? '%' . $value . '%' : $value
                        ];
                    }

                    if (isset($q['add_operator'])) {

                        switch ($q['add_operator']) {
                            case 'or':
                                $customers = $customers->orWhereRaw($queryCondition[0], $queryCondition[1]);
                                break;

                            default:
                                $customers = $customers->whereRaw($queryCondition[0], $queryCondition[1]);
                        }

                    } else {

                        $customers = $customers->whereRaw($queryCondition[0], $queryCondition[1]);
                    }
                }

                $select_fields = [];

                $select_fields[] = DB::raw('customers.id AS id');
                foreach ($fields_search_array as $field) {

                    if (substr($field, 0, strlen('mod_jobs')) == 'mod_jobs') {
                        $select_fields[] = DB::raw('JSON_UNQUOTE(JSON_EXTRACT(customers_mod_jobs.`values`, \'$.'. $field .'\')) AS '. $field);
                    } else {
                        $select_fields[] = DB::raw('customers.' . $field . ' AS ' . $field);
                    }
                }

                $data = $customers->select($select_fields);

                // Filtro RICERCA
                if (request('s')) {
                    $words = preg_split('/\s+/', trim(request('s')), -1, PREG_SPLIT_NO_EMPTY);
                    foreach ($words as $word) {
                        $data->where(function ($q) use ($fields_search_array, $word) {

                            foreach ($fields_search_array as $field) {

                                if (substr($field, 0, strlen('mod_jobs')) == 'mod_jobs') {

                                    $queryField = "JSON_UNQUOTE(JSON_EXTRACT(customers_mod_jobs.values, '$." . $field . "'))";

                                } else {

                                    $queryField = $field;
                                }

                                $q->orWhereRaw($queryField . ' like ?', ['%' . $word . '%']);
                            }

                        });
                    }
                }

                // Filtro ORDINAMENTO
                if (request('orderby') && request('ordertype')) {
                    $data->orderby(request('orderby'), strtoupper(request('ordertype')));
                }

                // Mostra la query
                /*$sql = $data->toSql();
                $bindings = $data->getBindings();

                $fullQuery = vsprintf(
                    str_replace('?', '%s', $sql),
                    array_map(fn($b) => is_null($b) ? 'NULL' : "'" . addslashes($b) . "'", $bindings)
                );

                dd($fullQuery);*/

                $data = $data->get();
                $data = $data->map(function ($customer) {

                    $values = is_array($customer->values)
                        ? $customer->values
                        : json_decode($customer->values ?? '{}', true);

                    unset($customer->values);

                    foreach ($values as $key => $value) {
                        $customer->{$key} = $value;
                    }

                    return $customer;
                });
            }
        }

        return (object) [
            'data' => $data,
            'report' => $report
        ];
    }
    /**
     * Display a listing of the resource.
     */
    public function index(string $id = null)
    {
        $reports = JobSettings::query()
            ->where('type', 'report')
            ->orderBy('title');

        $result = $this->get_data($id, $reports);

        // Filtro "visibile in lista" solo per il picker: un report nascosto
        // resta comunque raggiungibile direttamente via id (es. drill-down).
        $reportsList = (clone $reports)->where('visible', true)->get();

        return Inertia::render('JobsReports/List', [
            'data' => $result->data,
            'report' => $result->report,
            'reportSchema' => isset($result->report->schema) ? json_decode($result->report->schema, true) : [],
            'reports' => $reportsList,
            'filters' => array_merge(
                request()->all(['s', 'orderby', 'ordertype']),
                ['params' => request('params', [])]
            )
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function export_(string $id)
    {
        $reports = JobSettings::query()
            ->where('type', 'report');

        $results = $this->get_data($id, $reports);

        return Excel::download(
            new ReportExport($results->data),
            $results->report->title . '-' . date('YmdHis') . '.xlsx'
        );
    }

    public function export(string $id)
    {
        $reports = JobSettings::query()
            ->where('type', 'report');

        $results = $this->get_data($id, $reports);

        $schema = json_decode($results->report->schema, true)['table'];
        $columns = array_column($schema, 'field');  // chiavi per ordinare
        $labels  = array_column($schema, 'label'); // intestazioni

        /*$data = collect($results->data)->map(function ($row) use ($columns) {
            $row = (array) $row;
            $ordered = [];
            foreach ($columns as $col) {
                $ordered[$col] = $row[$col] ?? null;
            }
            return $ordered;
        });*/

        $data = collect($results->data)->map(function ($row) use ($columns) {
            // Normalizza sia array che oggetti Eloquent
            $row = $row instanceof \Illuminate\Database\Eloquent\Model
                ? $row->toArray()
                : (array) $row;

            $ordered = [];
            foreach ($columns as $col) {
                $ordered[$col] = $row[$col] ?? null;
            }
            return $ordered;
        });

        // Riga totali per le colonne con "total": true nello schema (come il <tfoot> di Table.vue)
        $totalColumns = array_column(array_filter($schema, fn ($c) => !empty($c['total'])), 'field');

        if ($totalColumns && $data->isNotEmpty()) {
            $totals = [];
            foreach ($columns as $i => $col) {
                $totals[$col] = in_array($col, $totalColumns, true)
                    ? round($data->sum(fn ($r) => is_numeric($r[$col]) ? (float) $r[$col] : 0), 2)
                    : ($i === 0 ? 'Totale' : null);
            }
            $data->push($totals);
        }

        return Excel::download(
            new ReportExport($data, $labels),
            $results->report->title . '-' . date('YmdHis') . '.xlsx'
        );
    }
}
