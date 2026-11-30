<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\ConfigBuilder;
use ICanBoogie\ActiveRecord\ConnectionRegistry;
use ICanBoogie\ActiveRecord\Model;
use ICanBoogie\ActiveRecord\ModelInstaller;
use ICanBoogie\ActiveRecord\ModelRegistry;
use ICanBoogie\ActiveRecord\StatementNotValid;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Test\ICanBoogie\Acme\ForeignKey\Author;
use Test\ICanBoogie\Acme\ForeignKey\Book;
use Test\ICanBoogie\Acme\ForeignKey\Chicken;
use Test\ICanBoogie\Acme\ForeignKey\Egg;
use Test\ICanBoogie\Acme\ForeignKey\Loan;
use Test\ICanBoogie\Acme\ForeignKey\Review;
use Test\ICanBoogie\Acme\ForeignKey\Vintage;
use Test\ICanBoogie\Acme\ForeignKey\Wine;
use Test\ICanBoogie\Acme\Schema\VintageYear;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;
use Test\ICanBoogie\SetStateHelper;

#[Group("db")]
final class ForeignKeyTest extends DbTestCase
{
    private ModelInstaller $installer;
    private Model $authors;
    private Model $books;
    private Model $reviews;
    private Model $loans;

    protected function setUp(): void
    {
        // Records are defined before the records they reference, install() must reorder them.
        $config = Fixtures::with_main_connection(new ConfigBuilder())
            ->add_record(Review::class)
            ->add_record(Loan::class)
            ->add_record(Book::class)
            ->add_record(Author::class)
            ->build();

        $models = new ModelRegistry(new ConnectionRegistry($config->connections), $config->models);
        $this->installer = new ModelInstaller($models);
        $this->installer->install();

        $this->authors = $models->model_for_record(Author::class);
        $this->books = $models->model_for_record(Book::class);
        $this->reviews = $models->model_for_record(Review::class);
        $this->loans = $models->model_for_record(Loan::class);
    }

    public function test_install_creates_referenced_tables_first(): void
    {
        $this->assertSame(
            [ Review::class => true, Loan::class => true, Book::class => true, Author::class => true ],
            $this->installer->is_installed()
        );
    }

    public function test_reference_must_exist(): void
    {
        $this->expectException(StatementNotValid::class);

        $this->books->save([ 'author_id' => 123, 'title' => "Orphan" ]);
    }

    public function test_on_delete_cascade(): void
    {
        $author_id = $this->authors->save([ 'name' => "Ursula" ]);
        $other_id = $this->authors->save([ 'name' => "Octavia" ]);
        $this->books->save([ 'author_id' => $author_id, 'title' => "The Dispossessed" ]);
        $this->books->save([ 'author_id' => $author_id, 'title' => "The Lathe of Heaven" ]);
        $this->books->save([ 'author_id' => $other_id, 'title' => "Kindred" ]);

        $this->authors->delete($author_id);

        $this->assertSame([ "Kindred" ], $this->books->query()->select('title')->all(\PDO::FETCH_COLUMN));
    }

    public function test_on_delete_set_null(): void
    {
        $author_id = $this->authors->save([ 'name' => "Ursula" ]);
        $book_id = $this->books->save([ 'author_id' => $author_id, 'title' => "The Dispossessed" ]);
        $review_id = $this->reviews->save([ 'book_id' => $book_id, 'body' => "Ambiguous" ]);

        $this->books->delete($book_id);

        $review = $this->reviews->find_one($review_id);
        assert($review instanceof Review);

        $this->assertNull($review->book_id);
        $this->assertSame("Ambiguous", $review->body);
    }

    public function test_on_delete_restrict(): void
    {
        $author_id = $this->authors->save([ 'name' => "Ursula" ]);
        $book_id = $this->books->save([ 'author_id' => $author_id, 'title' => "The Dispossessed" ]);
        $this->loans->save([ 'book_id' => $book_id, 'borrower' => "Shevek" ]);

        try {
            $this->books->delete($book_id);
            $this->fail("Expected StatementNotValid");
        } catch (StatementNotValid) {
            // expected
        }

        $this->assertTrue($this->books->query()->exists($book_id));
    }

    public function test_uninstall_drops_referencing_tables_first(): void
    {
        $this->installer->uninstall();

        $this->assertSame(
            [ Review::class => false, Loan::class => false, Book::class => false, Author::class => false ],
            $this->installer->is_installed()
        );
    }

    public function test_custom_primary_key_of_a_cached_config_can_be_referenced(): void
    {
        $config = SetStateHelper::export_import(
            Fixtures::with_main_connection(new ConfigBuilder())
                ->add_record(Wine::class)
                ->add_record(Vintage::class)
                ->build()
        );

        $models = new ModelRegistry(new ConnectionRegistry($config->connections), $config->models);
        new ModelInstaller($models)->install();

        $models->model_for_record(Vintage::class)->insert([ 'vintage_id' => 1982 ]);
        $wines = $models->model_for_record(Wine::class);
        $wine_id = $wines->save([ 'vintage_id' => 1982 ]);

        $actual = $config->models[Vintage::class]->table->schema->columns['vintage_id'];

        $this->assertInstanceOf(VintageYear::class, $actual);
        $this->assertTrue($wines->query()->exists($wine_id));
    }

    public function test_install_fails_on_cycle(): void
    {
        $config = Fixtures::with_main_connection(new ConfigBuilder())
            ->add_record(Chicken::class)
            ->add_record(Egg::class)
            ->build();

        $models = new ModelRegistry(new ConnectionRegistry($config->connections), $config->models);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            "Unable to order the installation of the models, foreign keys form a cycle: "
            . Chicken::class . " -> " . Egg::class . " -> " . Chicken::class
        );

        new ModelInstaller($models)->install();
    }
}
