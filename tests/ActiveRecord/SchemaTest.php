<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Test\ICanBoogie\Acme\Location;
use Test\ICanBoogie\Acme\Node;
use Test\ICanBoogie\SetStateHelper;

final class SchemaTest extends TestCase
{
    public function test_has_column(): void
    {
        $schema = new Schema([
            'id' => $id = new Schema\Serial(),
        ]);

        $this->assertTrue($schema->has_column('id'));
        $this->assertEquals($id, $schema->columns['id']);
    }

    #[DataProvider("has_column_primary")]
    public function test_has_column_primary(
        Schema $sut,
        bool $expected_has_single_column_primary,
        bool $expected_has_multi_column_primary
    ): void {
        $this->assertEquals($expected_has_single_column_primary, $sut->has_single_column_primary);
        $this->assertEquals($expected_has_multi_column_primary, $sut->has_multi_column_primary);
    }

    // @phpstan-ignore-next-line
    public static function has_column_primary(): array
    {
        return [
            [
                new Schema([
                    'id' => new Schema\Serial(),
                ]),
                false,
                false,
            ],
            [
                new Schema([
                    'id' => new Schema\Serial(),
                ], primary: 'id'),
                true,
                false,
            ],
            [
                new Schema([
                    'a' => new Schema\Character(),
                    'b' => new Schema\Character(),
                ], primary: [ 'a', 'b' ]),
                false,
                true,
            ],
        ];
    }

    public function test_export(): void
    {
        $schema = new Schema(
            columns: [
                't101' => new Schema\Boolean(
                    null: true,
                ),
                't102' => new Schema\Integer(
                    size: 4,
                    unsigned: true,
                    null: true,
                    unique: true,
                    default: 13,
                ),
                't103' => new Schema\Serial(
                    size: 8,
                ),
                't104' => new Schema\BelongsTo(
                    associate: Location::class,
                    size: 8,
                    null: true,
                    unique: true,
                    as: 'location',
                ),
                't105' => new Schema\BelongsTo(
                    associate: Location::class,
                    unsigned: true,
                    null: true,
                    on_delete: Schema\OnDelete::SetNull,
                ),

                't201' => new Schema\Decimal(
                    precision: 6,
                    scale: 3,
                    approximate: true,
                    null: true,
                    default: "123.456",
                    unique: true,
                ),

                't301' => new Schema\Date(
                    null: true,
                    default: "1977-06-06",
                    unique: true,
                ),
                't302' => new Schema\Time(
                    null: true,
                    default: "13:30:45",
                    unique: true,
                ),
                't303' => new Schema\DateTime(
                    null: true,
                    default: "1977-06-06T13:30:45",
                    unique: true,
                ),

                't401' => new Schema\Character(
                    size: 32,
                    fixed: true,
                    null: true,
                    default: "madonna",
                    unique: true,
                    collate: 'utf8_general_ci',
                ),
                't402' => new Schema\Binary(
                    size: 32,
                    fixed: true,
                    null: true,
                    default: "madonna",
                    unique: true,
                ),
                't403' => new Schema\Text(
                    size: Schema\Text::SIZE_MEDIUM,
                    null: true,
                    default: "madonna",
                    unique: true,
                    collate: 'utf8_general_ci',
                ),
                't404' => new Schema\Blob(
                    size: Schema\Blob::SIZE_MEDIUM,
                    null: true,
                    default: "madonna",
                    unique: true,
                ),
            ],
            primary: 'id',
            indexes: [
                new Schema\Index([ 'id', 'name' ])
            ],
            foreign_keys: [
                new Schema\ForeignKey('t105', 'locations', 'id', Schema\OnDelete::SetNull),
            ],
        );

        $actual = SetStateHelper::export_import($schema);

        $this->assertEquals($schema, $actual);
    }

    /**
     * @param array<non-empty-string, mixed> $values
     * @param array<non-empty-string, mixed> $expected
     */
    #[DataProvider('provide_test_filter')]
    public function test_filter(array $values, array $expected): void
    {
        $schema = new Schema([
            'id' => new Schema\Serial(),
            'title' => new Schema\Character(),
        ]);

        $this->assertEquals($expected, $schema->filter_values($values));
    }

    public static function provide_test_filter(): array // @phpstan-ignore-line
    {
        return [

            [
                [
                    'extraneous1' => uniqid(),
                    'extraneous2' => uniqid()
                ],
                []
            ],

            [
                [
                    'id' => 123,
                    'extraneous' => uniqid()
                ],
                [ 'id' => 123 ]
            ],

            [
                [
                    'id' => 123,
                    'title' => "ICanBoogie",
                    'extraneous' => uniqid()
                ],
                [ 'id' => 123, 'title' => "ICanBoogie" ]
            ]

        ];
    }

    public function test_comment_on_undefined_column_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The column `madonna`, used by a comment, is not defined");

        new Schema(
            columns: [ 'id' => new Schema\Serial() ],
            comments: [ 'madonna' => "Material girl" ],
        );
    }

    public function test_from(): void
    {
        $actual = Schema::from(Node::class);

        $this->assertNotNull($actual);
    }
}
