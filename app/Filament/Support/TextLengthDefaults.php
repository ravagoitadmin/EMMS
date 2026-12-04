<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Field;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * A maximum length for every text box and textarea, checked in the browser and on the server, so nothing longer than
 * its database column can hold is ever submitted. The limit is the column's own size when the field saves to a
 * VARCHAR/CHAR column (e.g. 10 for an asset type code), otherwise 255 for a text box and 5,000 for a textarea.
 *
 * Registered once in AppServiceProvider; a field can still set its own ->maxLength(). Number fields get none.
 */
class TextLengthDefaults
{
    public const TEXT_INPUT_MAX = 255;

    public const TEXTAREA_MAX = 5000;

    /**
     * Column sizes per table, read once per request (and cached for an hour).
     *
     * @var array<string, array<string, int>>
     */
    private static array $columnLengths = [];

    public static function configure(TextInput|Textarea $field): void
    {
        $field->maxLength(static fn (TextInput|Textarea $component): ?int => self::maxLengthFor($component));
    }

    public static function maxLengthFor(TextInput|Textarea $field): ?int
    {
        if ($field instanceof TextInput && $field->isNumeric()) {
            return null;
        }

        $default = $field instanceof Textarea ? self::TEXTAREA_MAX : self::TEXT_INPUT_MAX;
        $columnLength = self::columnLength($field);

        return $columnLength === null ? $default : min($columnLength, $default);
    }

    /** The number of characters a column of this type holds, when it is a VARCHAR/CHAR with a size. */
    public static function lengthFromColumnType(string $type): ?int
    {
        return preg_match('/^(?:var)?char\((\d+)\)/i', trim($type), $matches) === 1 ? (int) $matches[1] : null;
    }

    public static function flush(): void
    {
        self::$columnLengths = [];
    }

    private static function columnLength(Field $field): ?int
    {
        $modelClass = rescue(fn (): ?string => $field->getModel(), report: false);
        $column = $field->getName();

        if (! is_string($modelClass) || ! is_a($modelClass, Model::class, true) || str_contains($column, '.')) {
            return null;
        }

        $model = new $modelClass;
        $key = ($model->getConnectionName() ?? config('database.default')).'.'.$model->getTable();

        self::$columnLengths[$key] ??= self::readColumnLengths($model, $key);

        return self::$columnLengths[$key][$column] ?? null;
    }

    /**
     * @return array<string, int>
     */
    private static function readColumnLengths(Model $model, string $key): array
    {
        $cached = Cache::get("text-column-lengths.{$key}");

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $columns = Schema::connection($model->getConnectionName())->getColumns($model->getTable());
        } catch (Throwable) {
            return [];
        }

        $lengths = [];

        foreach ($columns as $column) {
            if (($length = self::lengthFromColumnType((string) ($column['type'] ?? ''))) !== null) {
                $lengths[$column['name']] = $length;
            }
        }

        if ($columns !== []) {
            Cache::put("text-column-lengths.{$key}", $lengths, now()->addHour());
        }

        return $lengths;
    }
}
