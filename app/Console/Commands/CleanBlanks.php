<?php

namespace App\Console\Commands;

use App\Models\CustomerModJob;
use App\Services\CustomerModJobService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CleanBlanks extends Command
{
    protected $signature = 'data:clean-blanks {--apply}';

    protected $description = 'Pulisce gli spazi vuoti lasciati dall\'import Excel: 1) spazi/NBSP/tab a inizio e fine nei campi testo di customers e nei valori dei fascicoli (customers_mod_jobs.values); 2) spazi doppi interni in nome, cognome, indirizzo, città, delegato; 3) istanze completamente vuote dei gruppi ripetuti (componenti famiglia, ISEE, note, segnalazioni), con rinumerazione. Stampa solo conteggi e nomi chiave, mai valori. Di default dry-run; usare --apply per salvare.';

    /** Colonne testo di customers da cui togliere gli spazi a inizio/fine. */
    private const CUSTOMER_TRIM = ['cod', 'number', 'name', 'surname', 'name_delegato', 'address', 'city', 'provincia', 'phone', 'note', 'note_alert', 'char1', 'char2', 'char3', 'c_group', 'channel'];

    /** Colonne in cui comprimere anche gli spazi doppi interni (non le note: possono essere formattate). */
    private const CUSTOMER_SQUEEZE = ['name', 'surname', 'name_delegato', 'address', 'city'];

    private const WS = '/^[\s\x{00A0}\x{200B}\x{FEFF}]+|[\s\x{00A0}\x{200B}\x{FEFF}]+$/u';

    public function handle()
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Modalità APPLY: le modifiche verranno salvate.' : 'Modalità DRY-RUN: nessuna modifica verrà salvata (usa --apply per applicare).');

        $customerStats = $this->cleanCustomers($apply);
        [$jobStats, $groupStats, $jobRows] = $this->cleanModJobs($apply);

        $this->line('');
        $this->info('customers — campi corretti per colonna');
        $this->table(['colonna', 'campi'], $this->toRows($customerStats));

        $this->info('fascicoli — valori con spazi a inizio/fine per campo');
        $this->table(['campo', 'valori'], $this->toRows($jobStats));

        $this->info('fascicoli — istanze vuote rimosse per gruppo');
        $this->table(['gruppo', 'istanze'], $this->toRows($groupStats));

        $this->info("Fascicoli modificati: {$jobRows}");

        if (!$apply) {
            $this->comment('Nessuna modifica salvata (dry-run). Rilanciare con --apply per applicare.');
        }

        return self::SUCCESS;
    }

    private function cleanCustomers(bool $apply): array
    {
        $stats = [];

        DB::table('customers')
            ->select(array_merge(['id'], self::CUSTOMER_TRIM))
            ->orderBy('id')
            ->chunk(500, function ($chunk) use (&$stats, $apply) {
                foreach ($chunk as $row) {
                    $update = [];

                    foreach (self::CUSTOMER_TRIM as $col) {
                        if (!is_string($row->$col)) {
                            continue;
                        }

                        $clean = preg_replace(self::WS, '', $row->$col);
                        if (in_array($col, self::CUSTOMER_SQUEEZE, true)) {
                            $clean = preg_replace('/[ \x{00A0}]{2,}/u', ' ', $clean);
                        }

                        if ($clean !== $row->$col) {
                            $update[$col] = $clean;
                            $stats[$col] = ($stats[$col] ?? 0) + 1;
                        }
                    }

                    if ($apply && $update) {
                        // updated_at invariato: è una pulizia tecnica, non una modifica dell'operatore
                        DB::table('customers')->where('id', $row->id)->update($update);
                    }
                }
            });

        return $stats;
    }

    private function cleanModJobs(bool $apply): array
    {
        $trimStats = [];
        $groupStats = [];
        $changedRows = 0;
        $bases = CustomerModJobService::dynamicBaseNames();

        CustomerModJob::query()->orderBy('id')->chunkById(100, function ($chunk) use (&$trimStats, &$groupStats, &$changedRows, $bases, $apply) {
            foreach ($chunk as $job) {
                $values = $job->values;
                if (!is_array($values) || empty($values)) {
                    continue;
                }

                $new = $this->trimTree($values, '', $trimStats);
                $new = $this->dropEmptyInstances($new, $bases, $groupStats);

                if ($new === $values) {
                    continue;
                }

                $changedRows++;

                if ($apply) {
                    $job->timestamps = false;
                    $job->values = $new;
                    $job->save();
                }
            }
        });

        return [$trimStats, $groupStats, $changedRows];
    }

    /** Trim ricorsivo delle stringhe; conta per nome campo (suffisso _N del gruppo tolto). */
    private function trimTree(array $data, string $key, array &$stats): array
    {
        foreach ($data as $k => $v) {
            $name = is_int($k) ? $key : preg_replace('/(_\d+)+$/', '', (string) $k);

            if (is_array($v)) {
                $data[$k] = $this->trimTree($v, $name, $stats);
            } elseif (is_string($v)) {
                $clean = preg_replace(self::WS, '', $v);
                if ($clean !== $v) {
                    $data[$k] = $clean;
                    $stats[$name] = ($stats[$name] ?? 0) + 1;
                }
            }
        }

        return $data;
    }

    /**
     * Istanze dei gruppi ripetuti senza nessun valore compilato: vengono
     * rimosse e il gruppo rinumerato (base, _1, _2, ...). Se tutte le istanze
     * di un gruppo sono vuote resta la sola base, come per un fascicolo nuovo.
     */
    private function dropEmptyInstances(array $values, array $bases, array &$stats): array
    {
        foreach ($bases as $base) {
            // solo famiglie con numerazione semplice (base, _1, _2, ...): chiavi legacy
            // a suffisso multiplo, "[]" e duplicati restano a mod-jobs:fix-dynamic-groups
            $keys = [];
            $legacy = false;
            foreach (array_keys($values) as $k) {
                if (!CustomerModJobService::isDynamicFamilyKey((string) $k, $base)) {
                    continue;
                }
                if (!preg_match('/^' . preg_quote($base, '/') . '(?:_(\d+))?$/', (string) $k, $m)) {
                    $legacy = true;
                    break;
                }
                $keys[(int) ($m[1] ?? -1)] = $k;
            }

            if ($legacy || count($keys) < 2) {
                continue;
            }

            ksort($keys);

            // istanza "compilata a vuoto": oggetto con campi, tutti vuoti ("[]" escluso)
            $isEmpty = fn ($v) => is_array($v) && $v !== [] && !array_is_list($v) && $this->isBlank($v);

            $kept = array_values(array_filter($keys, fn ($k) => !$isEmpty($values[$k])));
            if (count($kept) === count($keys)) {
                continue;
            }
            if (!$kept) {
                $kept = [$keys[array_key_first($keys)]]; // tutto vuoto: resta una sola istanza
            }

            $stats[$base] = ($stats[$base] ?? 0) + count($keys) - count($kept);

            $keptValues = array_map(fn ($k) => $values[$k], $kept);
            foreach ($keys as $k) {
                unset($values[$k]);
            }
            foreach ($keptValues as $i => $v) {
                $values[$i === 0 ? $base : "{$base}_{$i}"] = $v;
            }
        }

        return $values;
    }

    private function isBlank($value): bool
    {
        if (is_array($value)) {
            foreach ($value as $v) {
                if (!$this->isBlank($v)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || $value === '' || $value === false;
    }

    private function toRows(array $stats): array
    {
        ksort($stats);

        return $stats
            ? array_map(fn ($k, $v) => [$k, $v], array_keys($stats), $stats)
            : [['-', 0]];
    }
}
