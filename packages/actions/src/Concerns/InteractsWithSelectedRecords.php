<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Support\Authorization\DenyResponse;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use LogicException;

trait InteractsWithSelectedRecords
{
    protected bool | Closure $canAccessSelectedRecords = false;

    protected int $totalSelectedRecordsCount = 0;

    protected int $successfulSelectedRecordsCount = 0;

    protected bool $hasProcessedSelectedRecords = false;

    protected int $bulkAuthorizationFailureWithoutMessageCount = 0;

    protected int $bulkProcessingFailureWithoutMessageCount = 0;

    /**
     * @var array<string, array{response: Response, count: int}>
     */
    protected array $bulkAuthorizationFailures = [];

    /**
     * @var array<string, bool>
     */
    protected array $unauthorizedSelectedRecordKeys = [];

    /**
     * @var array<string, array{message: string | Closure, count: int}>
     */
    protected array $bulkProcessingFailureMessages = [];

    public function accessSelectedRecords(bool | Closure $condition = true): static
    {
        $this->canAccessSelectedRecords = $condition;

        return $this;
    }

    public function canAccessSelectedRecords(): bool
    {
        return (bool) $this->evaluate($this->canAccessSelectedRecords);
    }

    public function hasCanAccessSelectedRecords(): bool
    {
        return $this->canAccessSelectedRecords !== false;
    }

    public function getSelectedRecords(): EloquentCollection | Collection | LazyCollection
    {
        if (! $this->canAccessSelectedRecords()) {
            throw new LogicException("The action [{$this->getName()}] is attempting to access the selected records from the table, but it is not using [accessSelectedRecords()], so they are not available.");
        }

        $records = $this->getLivewire()->getSelectedTableRecords($this->shouldFetchSelectedRecords(), $this->getSelectedRecordsChunkSize());

        // The records can be injected again after the action has been called, for example into `after()`.
        // Counting them again would discard the failures, and miss the records that were deleted.
        if ($this->hasProcessedSelectedRecords) {
            return $records;
        }

        $this->totalSelectedRecordsCount = ($records instanceof LazyCollection)
            ? $this->getLivewire()->getSelectedTableRecordsQuery(shouldFetchSelectedRecords: false)->count()
            : $records->count();
        $this->successfulSelectedRecordsCount = $this->totalSelectedRecordsCount;

        return $records;
    }

    public function getSelectedRecordsQuery(): Builder
    {
        if (! $this->canAccessSelectedRecords()) {
            throw new LogicException("The action [{$this->getName()}] is attempting to access the selected records query from the table, but it is not using [accessSelectedRecords()], so they are not available.");
        }

        return $this->getLivewire()->getSelectedTableRecordsQuery(shouldFetchSelectedRecords: false, chunkSize: $this->getSelectedRecordsChunkSize());
    }

    public function getIndividuallyAuthorizedSelectedRecords(): EloquentCollection | Collection | LazyCollection
    {
        if (! $this->shouldAuthorizeIndividualRecords()) {
            return $this->getSelectedRecords();
        }

        if (! $this->hasProcessedSelectedRecords) {
            $this->bulkAuthorizationFailureWithoutMessageCount = 0;
            $this->bulkAuthorizationFailures = [];
            $this->unauthorizedSelectedRecordKeys = [];
        }

        // Chunked records are not authorized until the collection is iterated.
        return $this->getSelectedRecords()->filter(function (Model $record): bool {
            $response = $this->getIndividualRecordAuthorizationResponse($record);

            if ($response->allowed()) {
                return true;
            }

            $this->reportBulkAuthorizationFailure($record, $response);

            return false;
        });
    }

    protected function reportBulkAuthorizationFailure(Model $record, Response $response): void
    {
        $recordKey = $this->getLivewire()->getTableRecordKey($record);

        // Chunked records are authorized each time that the collection is iterated.
        if ($this->hasProcessedSelectedRecords || array_key_exists($recordKey, $this->unauthorizedSelectedRecordKeys)) {
            return;
        }

        $this->unauthorizedSelectedRecordKeys[$recordKey] = true;
        $this->successfulSelectedRecordsCount--;

        if (($response instanceof DenyResponse) && filled($responseKey = $response->getKey())) {
            $failureKey = "key.{$responseKey}";
        } elseif (filled($responseMessage = $response->message())) {
            $failureKey = "message.{$responseMessage}";
        } else {
            $this->bulkAuthorizationFailureWithoutMessageCount++;

            return;
        }

        $this->bulkAuthorizationFailures[$failureKey] ??= ['response' => $response, 'count' => 0];
        $this->bulkAuthorizationFailures[$failureKey]['count']++;
    }

    public function reportBulkProcessingFailure(?string $key = null, string | Closure | null $message = null): void
    {
        if (filled($key)) {
            $this->bulkProcessingFailureMessages[$key] = [
                'message' => $message,
                'count' => ($this->bulkProcessingFailureMessages[$key]['count'] ?? 0) + 1,
            ];
        } else {
            $this->bulkProcessingFailureWithoutMessageCount++;
        }

        $this->successfulSelectedRecordsCount--;
    }

    public function reportBulkProcessingSuccessfulRecordsCount(int $count): void
    {
        $this->bulkProcessingFailureWithoutMessageCount = $this->successfulSelectedRecordsCount - $count;
        $this->successfulSelectedRecordsCount = $count;
    }

    public function reportCompleteBulkProcessingFailure(?string $key = null, string | Closure | null $message = null): void
    {
        if (filled($key)) {
            $this->bulkProcessingFailureMessages[$key] = [
                'message' => $message,
                'count' => $this->getTotalSelectedRecordsCount(),
            ];
        } else {
            $this->bulkProcessingFailureWithoutMessageCount += $this->getTotalSelectedRecordsCount();
        }

        $this->successfulSelectedRecordsCount = 0;
    }

    /**
     * @return array<string>
     */
    public function getBulkAuthorizationFailureMessages(): array
    {
        return array_values(array_filter(
            array_map(
                fn (array $failure): ?string => ($failure['response'] instanceof DenyResponse)
                    ? $failure['response']->message($failure['count'], $this->totalSelectedRecordsCount)
                    : $failure['response']->message(),
                $this->bulkAuthorizationFailures,
            ),
            filled(...),
        ));
    }

    /**
     * @return array<string>
     */
    public function getBulkProcessingFailureMessages(): array
    {
        return array_reduce(
            $this->bulkProcessingFailureMessages,
            function (array $carry, array $failure): array {
                if (blank($failure['message'])) {
                    return $carry;
                }

                $carry[] = $this->evaluate($failure['message'], [
                    'count' => $failure['count'],
                    'failureCount' => $failure['count'],
                    'isAll' => $failure['count'] === $this->totalSelectedRecordsCount,
                    'total' => $this->totalSelectedRecordsCount,
                    'totalCount' => $this->totalSelectedRecordsCount,
                ]);

                return $carry;
            },
            initial: [],
        );
    }

    public function getTotalSelectedRecordsCount(): int
    {
        return $this->totalSelectedRecordsCount;
    }
}
