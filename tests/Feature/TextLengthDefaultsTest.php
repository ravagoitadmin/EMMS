<?php

namespace Tests\Feature;

use App\Filament\Support\TextLengthDefaults;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every text box and textarea is limited to what its database column holds.
 */
class TextLengthDefaultsTest extends TestCase
{
    /** @var class-string<Model> */
    private string $sampleModel;

    protected function setUp(): void
    {
        parent::setUp();

        TextLengthDefaults::flush();

        DB::statement('create table length_samples (id integer primary key, code varchar(10), name varchar(255), title varchar(255), description text, notes text)');

        $this->sampleModel = (new class extends Model
        {
            protected $table = 'length_samples';
        })::class;
    }

    protected function tearDown(): void
    {
        TextLengthDefaults::flush();

        parent::tearDown();
    }

    private function maxLengthOf(TextInput|Textarea $field): ?int
    {
        Schema::make()->model($this->sampleModel)->components([$field])->getComponents();

        return $field->getMaxLength();
    }

    public function test_a_text_box_is_limited_to_its_columns_size(): void
    {
        $this->assertSame(10, $this->maxLengthOf(TextInput::make('code')));
        $this->assertSame(255, $this->maxLengthOf(TextInput::make('name')));
    }

    public function test_a_text_box_on_a_text_column_or_without_a_column_gets_255(): void
    {
        $this->assertSame(255, $this->maxLengthOf(TextInput::make('notes')));
        $this->assertSame(255, $this->maxLengthOf(TextInput::make('not_a_column')));
        $this->assertSame(255, TextInput::make('search')->getMaxLength());
    }

    public function test_a_textarea_gets_5000_unless_its_column_holds_less(): void
    {
        $this->assertSame(5000, $this->maxLengthOf(Textarea::make('description')));
        $this->assertSame(255, $this->maxLengthOf(Textarea::make('title')));
        $this->assertSame(5000, Textarea::make('remarks')->getMaxLength());
    }

    public function test_number_fields_and_fields_with_their_own_limit_are_left_alone(): void
    {
        $this->assertNull($this->maxLengthOf(TextInput::make('code')->numeric()));
        $this->assertSame(4, $this->maxLengthOf(TextInput::make('code')->maxLength(4)));
    }

    public function test_the_limit_is_checked_on_the_server(): void
    {
        $field = TextInput::make('code');
        $this->maxLengthOf($field);

        $this->assertContains('max:10', $field->getValidationRules());
    }

    public function test_column_sizes_are_read_from_the_column_type(): void
    {
        $this->assertSame(10, TextLengthDefaults::lengthFromColumnType('varchar(10)'));
        $this->assertSame(36, TextLengthDefaults::lengthFromColumnType('CHAR(36)'));
        $this->assertSame(255, TextLengthDefaults::lengthFromColumnType('varchar(255) character set utf8mb4'));
        $this->assertNull(TextLengthDefaults::lengthFromColumnType('text'));
        $this->assertNull(TextLengthDefaults::lengthFromColumnType('varchar'));
    }
}
