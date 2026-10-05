<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Services;

use App\Exceptions\ApprovalException;
use App\Exceptions\InsufficientStockException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Inventoros\Plugins\CsvImportExport\Entities\ImportContext;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\RunError;
use Inventoros\Plugins\CsvImportExport\Support\ActingUser;
use Inventoros\Plugins\CsvImportExport\Support\FileProblem;
use Inventoros\Plugins\CsvImportExport\Support\Files;
use Inventoros\Plugins\CsvImportExport\Support\PermissionLost;
use Inventoros\Plugins\CsvImportExport\Support\RowFailed;
use Inventoros\Plugins\CsvImportExport\Support\SpreadsheetReader;

/**
 * Checks (dry run) and imports the rows of an uploaded file.
 *
 * Both passes stream the working copy row by row, so file size does not
 * matter for memory. Progress is written to the run as it goes, for the
 * progress bar.
 *
 * The import is exactly-once per row: each row is planned, applied and
 * counted inside one database transaction that also moves the run's cursor
 * (committed_rows). If the worker dies or the job is retried, the import
 * resumes after the last committed row and nothing is applied twice.
 */
final class ImportProcessor
{
    /** Row errors kept per run (all rows are still counted). */
    public const MAX_STORED_ERRORS = 5000;

    private const PROGRESS_EVERY = 250;

    /**
     * Exceptions that reject one row and let the import go on.
     *
     * @var array<int, class-string<\Throwable>>
     */
    private const ROW_EXCEPTIONS = [
        RowFailed::class,
        InsufficientStockException::class,
        ApprovalException::class,
        AuthorizationException::class,
        InvalidArgumentException::class,
        UniqueConstraintViolationException::class,
    ];

    public function validate(Run $run): void
    {
        $user = PermissionLost::importer($run);
        $entity = Registry::get($run->entity);

        ActingUser::run($user, function () use ($run, $user, $entity): void {
            $run->forceFill(['status' => Run::STATUS_VALIDATING, 'started_at' => now(), 'message' => null])->save();

            $total = $this->prepareWorkingCopy($run);
            RunError::query()->where('run_id', $run->id)->delete();
            $run->forceFill([
                'total_rows' => $total, 'processed_rows' => 0, 'committed_rows' => 0,
                'created_count' => 0, 'updated_count' => 0, 'unchanged_count' => 0, 'held_count' => 0, 'error_count' => 0,
            ])->save();

            $context = new ImportContext($user, $run->organization_id, $run);
            $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'errors' => 0];
            $buffer = [];
            $stored = 0;
            $processed = 0;

            foreach (SpreadsheetReader::rows(Files::absolute(Files::workingCopy($run))) as $line => $row) {
                $plan = $entity->plan(Mapping::values($run->mapping ?? [], $row), $line, $context);
                $processed++;

                if ($plan->failed()) {
                    $counts['errors']++;
                    foreach ($plan->errors as $error) {
                        if ($stored++ < self::MAX_STORED_ERRORS) {
                            $buffer[] = $this->errorRow($run, RunError::PHASE_VALIDATION, $line, $error['field'], $error['message'], $row);
                        }
                    }
                } else {
                    $counts[$plan->action]++;
                }

                if (count($buffer) >= 200) {
                    RunError::query()->insert($buffer);
                    $buffer = [];
                }

                if ($processed % self::PROGRESS_EVERY === 0) {
                    $run->forceFill(['processed_rows' => $processed])->save();
                }
            }

            if ($buffer !== []) {
                RunError::query()->insert($buffer);
            }

            $run->forceFill([
                'status' => Run::STATUS_VALIDATED,
                'processed_rows' => $processed,
                'created_count' => $counts['create'],
                'updated_count' => $counts['update'],
                'unchanged_count' => $counts['unchanged'],
                'error_count' => $counts['errors'],
                'finished_at' => now(),
            ])->save();
        });
    }

    public function import(Run $run): void
    {
        if ($run->status === Run::STATUS_COMPLETED) {
            return;
        }

        $user = PermissionLost::importer($run);
        $entity = Registry::get($run->entity);

        ActingUser::run($user, function () use ($run, $user, $entity): void {
            if ($run->status === Run::STATUS_QUEUED) {
                // A fresh start: the counts and errors so far were the dry
                // run's. Every row is checked again, so its errors return.
                RunError::query()->where('run_id', $run->id)->delete();
                $run->forceFill([
                    'status' => Run::STATUS_IMPORTING, 'committed_rows' => 0, 'started_at' => now(), 'finished_at' => null,
                    'created_count' => 0, 'updated_count' => 0, 'unchanged_count' => 0, 'held_count' => 0, 'error_count' => 0,
                ])->save();
            }

            if (! is_file(Files::absolute(Files::workingCopy($run)))) {
                $this->prepareWorkingCopy($run);
            }

            $context = new ImportContext($user, $run->organization_id, $run);
            $resumeAfter = $run->committed_rows;
            $index = 0;

            foreach (SpreadsheetReader::rows(Files::absolute(Files::workingCopy($run))) as $line => $row) {
                $index++;
                $values = Mapping::values($run->mapping ?? [], $row);

                if ($index <= $resumeAfter) {
                    // Already imported before a retry: only replay the
                    // duplicate check so later rows still see these keys.
                    $entity->plan($values, $line, $context);

                    continue;
                }

                $this->importRow($run, $entity, $context, $values, $line, $index, $row);
            }

            $run->refresh();
            $run->forceFill([
                'status' => Run::STATUS_COMPLETED,
                'processed_rows' => $run->committed_rows,
                'finished_at' => now(),
                'message' => null,
            ])->save();
        });
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<int, string>  $row
     */
    private function importRow(Run $run, $entity, ImportContext $context, array $values, int $line, int $index, array $row): void
    {
        try {
            DB::transaction(function () use ($run, $entity, $context, $values, $line, $index): void {
                $plan = $entity->plan($values, $line, $context);
                if ($plan->failed()) {
                    throw new RowRejected($plan);
                }

                $outcome = $entity->apply($plan, $context);
                $this->advance($run, $index, match ($outcome) {
                    'created' => 'created_count',
                    'updated' => 'updated_count',
                    'held' => 'held_count',
                    default => 'unchanged_count',
                });
            });
        } catch (\Throwable $e) {
            $errors = match (true) {
                $e instanceof RowRejected => $e->plan->errors,
                $e instanceof RowFailed => [['field' => $e->field, 'message' => $e->getMessage()]],
                $e instanceof UniqueConstraintViolationException => [['field' => null, 'message' => 'Another record with the same code was created while the import ran.']],
                $this->isRowException($e) => [['field' => null, 'message' => $e->getMessage()]],
                default => throw $e,
            };

            DB::transaction(function () use ($run, $index, $line, $errors, $row): void {
                $stored = RunError::query()->where('run_id', $run->id)->count();
                foreach ($errors as $error) {
                    if ($stored++ < self::MAX_STORED_ERRORS) {
                        RunError::query()->insert($this->errorRow($run, RunError::PHASE_IMPORT, $line, $error['field'], $error['message'], $row));
                    }
                }
                $this->advance($run, $index, 'error_count');
            });
        }
    }

    private function advance(Run $run, int $index, string $counter): void
    {
        Run::query()->whereKey($run->id)->update([
            'committed_rows' => $index,
            'processed_rows' => $index,
            $counter => DB::raw($counter.' + 1'),
            'updated_at' => now(),
        ]);
    }

    private function isRowException(\Throwable $e): bool
    {
        foreach (self::ROW_EXCEPTIONS as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function prepareWorkingCopy(Run $run): int
    {
        if ($run->file_path === null || ! Files::disk()->exists($run->file_path)) {
            throw new FileProblem('The uploaded file is no longer available. Upload it again.');
        }

        return SpreadsheetReader::toWorkingCopy(
            Files::absolute($run->file_path),
            $run->format,
            Files::absolute(Files::workingCopy($run)),
        );
    }

    /**
     * @param  array<int, string>  $row
     * @return array<string, mixed>
     */
    private function errorRow(Run $run, string $phase, int $line, ?string $field, string $message, array $row): array
    {
        return [
            'organization_id' => $run->organization_id,
            'run_id' => $run->id,
            'phase' => $phase,
            'row_number' => $line,
            'field' => $field,
            'message' => mb_substr($message, 0, 500),
            'values' => json_encode(array_slice($row, 0, 100)),
            'created_at' => now(),
        ];
    }
}
