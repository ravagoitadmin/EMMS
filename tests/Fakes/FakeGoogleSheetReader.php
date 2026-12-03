<?php

namespace Tests\Fakes;

use App\Services\Google\GoogleSheetReader;
use RuntimeException;

/**
 * A Google Sheets reader that serves fixed rows instead of calling Google.
 */
class FakeGoogleSheetReader extends GoogleSheetReader
{
    /** Tabs read so far, in order (a batch read counts once per tab). */
    public array $reads = [];

    /**
     * @param  array<string, list<array<string, string|null>>>  $sheets  tab => rows
     * @param  string|null  $failWith  every read fails with this message
     * @param  list<string>|null  $known  only these tabs exist; any other fails ("Sheet x is unreadable"). Null: a missing tab is empty.
     */
    public function __construct(private array $sheets = [], private ?string $failWith = null, private ?array $known = null) {}

    public function rows(string $sheetName, array $columns): array
    {
        $this->reads[] = $sheetName;

        if ($this->failWith !== null) {
            throw new RuntimeException($this->failWith);
        }

        if ($this->known !== null && ! in_array($sheetName, $this->known, true)) {
            throw new RuntimeException("Sheet {$sheetName} is unreadable");
        }

        return $this->sheets[$sheetName] ?? [];
    }

    public function rowsOfSheets(array $sheets): array
    {
        $result = [];

        foreach ($sheets as $name => $columns) {
            $result[$name] = $this->rows($name, $columns);
        }

        return $result;
    }
}
