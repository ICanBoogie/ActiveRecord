<?php

namespace Test\ICanBoogie\ActiveRecord\Driver;

use ICanBoogie\ActiveRecord\Driver\TableRendererForSQLite;
use ICanBoogie\ActiveRecord\Schema;
use ICanBoogie\ActiveRecord\Schema\BelongsTo;
use ICanBoogie\ActiveRecord\Schema\Binary;
use ICanBoogie\ActiveRecord\Schema\Blob;
use ICanBoogie\ActiveRecord\Schema\Boolean;
use ICanBoogie\ActiveRecord\Schema\Character;
use ICanBoogie\ActiveRecord\Schema\Date;
use ICanBoogie\ActiveRecord\Schema\DateTime;
use ICanBoogie\ActiveRecord\Schema\Decimal;
use ICanBoogie\ActiveRecord\Schema\ForeignKey;
use ICanBoogie\ActiveRecord\Schema\Index;
use ICanBoogie\ActiveRecord\Schema\Integer;
use ICanBoogie\ActiveRecord\Schema\OnDelete;
use ICanBoogie\ActiveRecord\Schema\Serial;
use ICanBoogie\ActiveRecord\Schema\Text;
use ICanBoogie\ActiveRecord\Schema\Time;
use ICanBoogie\ActiveRecord\Schema\Timestamp;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Test\ICanBoogie\Acme\Article;
use Test\ICanBoogie\Acme\Equipment;
use Test\ICanBoogie\Acme\Location;
use Test\ICanBoogie\Acme\Schema\Uuid;

#[Group("db")]
#[Group("sqlite")]
final class TableRendererForSQLiteTest extends TestCase
{
    #[DataProvider('provideRender')]
    public function test_render(Schema $schema, string $expected): void
    {
        $prefixed_table_name = 'tblSample';

        $renderer = new TableRendererForSQLite();
        $actual = $renderer->render($schema, $prefixed_table_name);

        $this->assertEquals($expected, $actual);

        $pdo = new PDO('sqlite::memory:');
        $pdo->exec($actual);
    }

    public function test_render_foreign_keys(): void
    {
        $schema = new Schema(
            columns: [
                'id' => new Serial(),
                'author_id' => new BelongsTo(Article::class, unsigned: true, on_delete: OnDelete::Cascade),
                'reviewer_id' => new BelongsTo(Article::class, null: true, on_delete: OnDelete::SetNull),
            ],
            primary: 'id',
            foreign_keys: [
                new ForeignKey('author_id', 'authors', 'id', OnDelete::Cascade),
                new ForeignKey('reviewer_id', 'people', 'id', OnDelete::SetNull),
            ],
        );

        $renderer = new TableRendererForSQLite('prefix_');
        $actual = $renderer->render($schema, 'prefix_books');

        $this->assertEquals(<<<SQL
        CREATE TABLE prefix_books (
        id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
        author_id INTEGER NOT NULL,
        reviewer_id INTEGER NULL,

        FOREIGN KEY (author_id) REFERENCES prefix_authors (id) ON DELETE CASCADE,
        FOREIGN KEY (reviewer_id) REFERENCES prefix_people (id) ON DELETE SET NULL
        );
        SQL, $actual);
    }

    public function test_render_prefixed_unnamed_index(): void
    {
        $schema = new Schema(
            columns: [
                'id' => new Serial(),
                'status' => new Character(32),
            ],
            primary: 'id',
            indexes: [ new Index('status') ],
        );

        $renderer = new TableRendererForSQLite('prefix_');
        $actual = $renderer->render($schema, 'prefix_books');

        $this->assertEquals(<<<SQL
        CREATE TABLE prefix_books (
        id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
        status VARCHAR(32) NOT NULL
        );

        CREATE INDEX prefix_books_status ON prefix_books (status);
        SQL, $actual);
    }

    /**
     * @param non-empty-string|non-empty-array<non-empty-string> $primary
     */
    #[DataProvider('provide_primary_key_not_made_of_the_serial')]
    public function test_render_fails_when_a_serial_is_not_the_whole_primary_key(
        string|array $primary,
        string $expected
    ): void {
        $schema = new Schema(
            columns: [
                'tenant_id' => new Integer(),
                'id' => new Serial(),
            ],
            primary: $primary,
        );

        $renderer = new TableRendererForSQLite();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            "SQLite requires the `Serial` column `id` to be the whole primary key, which is: $expected"
        );

        $renderer->render($schema, 'tblSample');
    }

    /**
     * @return array<string, array{ non-empty-string|non-empty-array<non-empty-string>, string }>
     */
    public static function provide_primary_key_not_made_of_the_serial(): array
    {
        return [

            "The serial is part of a multi-column primary key" => [ [ 'tenant_id', 'id' ], "`tenant_id`, `id`" ],
            "The primary key is another column" => [ 'tenant_id', "`tenant_id`" ],

        ];
    }

    public function test_render_ignores_comments(): void
    {
        $columns = [
            'id' => new Serial(),
            'title' => new Character(32),
        ];

        $renderer = new TableRendererForSQLite();
        $expected = $renderer->render(new Schema($columns, primary: 'id'), 'tblSample');
        $actual = $renderer->render(
            new Schema($columns, primary: 'id', comments: [ 'title' => "The title" ]),
            'tblSample'
        );

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<array{ Schema, string }>
     */
    public static function provideRender(): array
    {
        return [

            "A bit of everything" => [
                new Schema(
                    columns: [
                        'i1' => new Boolean(),
                        'i2' => new Integer(),
                        'i3' => new Integer(size: Integer::SIZE_BIG),
                        'i4' => new BelongsTo(Article::class),
                        'i5' => new BelongsTo(Article::class, null: true),
                        'i6' => new Serial(),

                        'c1' => new Character(),
                        'c2' => new Character(11, fixed: true),
                        'c3' => new Binary(),
                        'c4' => new Binary(11, fixed: true),
                        'c5' => new Text(),
                        'c6' => new Text(size: Text::SIZE_LONG),
                        'c7' => new Blob(),
                        'c8' => new Blob(size: Blob::SIZE_LONG),

                        't1' => new DateTime(),
                        't2' => new DateTime(default: DateTime::CURRENT_TIMESTAMP),
                        't3' => new Timestamp(),
                        't4' => new Timestamp(default: Timestamp::CURRENT_TIMESTAMP),
                        't5' => new Date(),
                        't6' => new Date(default: Date::CURRENT_DATE),
                        't7' => new Time(),
                        't8' => new Time(default: Time::CURRENT_TIME),
                    ],
                    primary: 'i6',
                    indexes: [
                        new Index('c1'),
                        new Index('c2', unique: true),
                        new Index('c3', unique: true),
                        new Index('c4', unique: true, name: 'idx_c4'),
                        new Index([ 'i2', 'i3' ], name: 'idx_i2'),
                    ],
                ),
                <<<SQL
                CREATE TABLE tblSample (
                i1 BOOLEAN NOT NULL,
                i2 INTEGER(4) NOT NULL,
                i3 INTEGER(8) NOT NULL,
                i4 INTEGER NOT NULL,
                i5 INTEGER NULL,
                i6 INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                c1 VARCHAR(255) NOT NULL,
                c2 CHAR(11) NOT NULL,
                c3 VARBINARY(255) NOT NULL,
                c4 BINARY(11) NOT NULL,
                c5 TEXT NOT NULL,
                c6 LONGTEXT NOT NULL,
                c7 BLOB NOT NULL,
                c8 LONGBLOB NOT NULL,
                t1 DATETIME NOT NULL,
                t2 DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                t3 TIMESTAMP NOT NULL,
                t4 TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                t5 DATE NOT NULL,
                t6 DATE NOT NULL DEFAULT CURRENT_DATE,
                t7 TIME NOT NULL,
                t8 TIME NOT NULL DEFAULT CURRENT_TIME,

                UNIQUE (c2),
                UNIQUE (c3)
                );

                CREATE INDEX tblSample_c1 ON tblSample (c1);
                CREATE UNIQUE INDEX idx_c4 ON tblSample (c4);
                CREATE INDEX idx_i2 ON tblSample (i2, i3);
                SQL,
            ],

            "SQLite: A Serial must be the primary key" => [
                new Schema(
                    columns: [
                        'id' => new Serial(),
                    ],
                ),
                <<<SQL
                CREATE TABLE tblSample (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL UNIQUE
                );
                SQL,
            ],

            'Multi-column named index' => [
                new Schema(
                    columns: [
                        'first_name' => new Character(),
                        'last_name' => new Character(),
                        'email' => new Character(unique: true),
                    ],
                    indexes: [
                        new Index([ 'first_name', 'last_name' ], name: 'name'),
                    ]
                ),
                <<<SQL
                CREATE TABLE tblSample (
                first_name VARCHAR(255) NOT NULL,
                last_name VARCHAR(255) NOT NULL,
                email VARCHAR(255) NOT NULL UNIQUE
                );

                CREATE INDEX name ON tblSample (first_name, last_name);
                SQL,
            ],

            'Multi-column nameless index' => [
                new Schema(
                    columns: [
                        'first_name' => new Character(),
                        'last_name' => new Character(),
                        'email' => new Character(unique: true),
                    ],
                    indexes: [
                        new Index([ 'first_name', 'last_name' ]),
                    ]
                ),
                <<<SQL
                CREATE TABLE tblSample (
                first_name VARCHAR(255) NOT NULL,
                last_name VARCHAR(255) NOT NULL,
                email VARCHAR(255) NOT NULL UNIQUE
                );

                CREATE INDEX tblSample_first_name_last_name ON tblSample (first_name, last_name);
                SQL,
            ],

            'A column that is the whole primary key needs no UNIQUE constraint' => [
                new Schema(
                    columns: [
                        'code' => new Character(4, fixed: true, unique: true),
                    ],
                    primary: 'code'
                ),
                <<<SQL
                CREATE TABLE tblSample (
                code CHAR(4) NOT NULL,

                PRIMARY KEY (code)
                );
                SQL,
            ],

            'Multi-column primary key' => [
                new Schema(
                    columns: [
                        'equipment_id' => new BelongsTo(Equipment::class),
                        'location_id' => new BelongsTo(Location::class),
                        'location_hint' => new Character(null: true),
                    ],
                    primary: [ 'equipment_id', 'location_id' ]
                ),
                <<<SQL
                CREATE TABLE tblSample (
                equipment_id INTEGER NOT NULL,
                location_id INTEGER NOT NULL,
                location_hint VARCHAR(255) NULL,

                PRIMARY KEY (equipment_id, location_id)
                );
                SQL,
            ],

            'A custom column' => [
                new Schema(
                    columns: [
                        'uuid' => new Uuid(),
                    ]
                ),
                <<<SQL
                CREATE TABLE tblSample (
                uuid CHAR(40) NOT NULL
                );
                SQL,
            ],

            'Custom columns are rendered as the columns they extend' => [
                new Schema(
                    columns: [
                        'id' => new Serial(),
                        'year' => new readonly class (Integer::SIZE_SMALL, true, default: 1977) extends Integer {},
                        'enabled' => new readonly class (default: true) extends Boolean {},
                        'price' => new readonly class (6, 2) extends Decimal {},
                        'title' => new readonly class (80, null: true, collate: 'NOCASE') extends Character {},
                        'hash' => new readonly class (16, fixed: true) extends Binary {},
                        'body' => new readonly class (Text::SIZE_LONG) extends Text {},
                        'data' => new readonly class () extends Blob {},
                        'created_at' => new readonly class (default: 'CURRENT_TIMESTAMP') extends DateTime {},
                        'updated_at' => new readonly class () extends Timestamp {},
                        'born_on' => new readonly class () extends Date {},
                        'opens_at' => new readonly class () extends Time {},
                    ],
                    primary: 'id',
                ),
                <<<SQL
                CREATE TABLE tblSample (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                year INTEGER(2) NOT NULL DEFAULT 1977,
                enabled BOOLEAN NOT NULL DEFAULT TRUE,
                price DECIMAL(6, 2) NOT NULL,
                title VARCHAR(80) NULL COLLATE NOCASE,
                hash BINARY(16) NOT NULL,
                body LONGTEXT NOT NULL,
                data BLOB NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL,
                born_on DATE NOT NULL,
                opens_at TIME NOT NULL
                );
                SQL,
            ],

            'Default values' => [
                new Schema(
                    columns: [
                        'i' => new Integer(default: 13),
                        'd' => new Decimal(6, 3, default: "123.456"),
                        'c1' => new Character(default: "madonna"),
                        'c2' => new Character(default: "it's"),
                        'c3' => new Character(default: "back\\slash"),
                        'c4' => new Character(default: "123"),
                        't' => new Date(default: "1977-06-06"),
                        'b1' => new Boolean(default: true),
                        'b2' => new Boolean(null: true, default: false),
                    ],
                ),
                <<<SQL
                CREATE TABLE tblSample (
                i INTEGER(4) NOT NULL DEFAULT 13,
                d DECIMAL(6, 3) NOT NULL DEFAULT 123.456,
                c1 VARCHAR(255) NOT NULL DEFAULT 'madonna',
                c2 VARCHAR(255) NOT NULL DEFAULT 'it''s',
                c3 VARCHAR(255) NOT NULL DEFAULT 'back\\slash',
                c4 VARCHAR(255) NOT NULL DEFAULT '123',
                t DATE NOT NULL DEFAULT '1977-06-06',
                b1 BOOLEAN NOT NULL DEFAULT TRUE,
                b2 BOOLEAN NULL DEFAULT FALSE
                );
                SQL,
            ],

        ];
    }
}
