<?php

namespace Test\ICanBoogie\ActiveRecord;

use Closure;
use ICanBoogie\ActiveRecord\Model;
use ICanBoogie\ActiveRecord\ModelInstaller;
use ICanBoogie\ActiveRecord\Query;
use ICanBoogie\ActiveRecord\StaticModelProvider;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\ICanBoogie\Acme\Article;
use Test\ICanBoogie\Acme\Comment;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;

#[Group("db")]
final class QueryDeleteTest extends DbTestCase
{
    /**
     * @var Model<Article>
     */
    private Model $articles;

    /**
     * @var Model<Comment>
     */
    private Model $comments;

    private int $first;
    private int $second;

    protected function setUp(): void
    {
        $models = Fixtures::only_models('nodes', 'articles', 'comments');

        new ModelInstaller($models)->install();
        StaticModelProvider::set(fn() => $models);

        $this->articles = $models->model_for_record(Article::class);
        $this->comments = $models->model_for_record(Comment::class);

        $this->first = $this->articles->save([ 'title' => "one", 'body' => "one", 'rating' => 1 ]);
        $this->second = $this->articles->save([ 'title' => "two", 'body' => "two", 'rating' => 2 ]);

        foreach ([ [ $this->first, "a" ], [ $this->first, "b" ], [ $this->second, "c" ] ] as [ $nid, $body ]) {
            $this->comments->save([ 'nid' => $nid, 'body' => $body ]);
        }
    }

    protected function tearDown(): void
    {
        StaticModelProvider::reset();

        parent::tearDown();
    }

    public function test_delete_the_records_matching_the_conditions(): void
    {
        $actual = $this->comments->where([ 'nid' => $this->first ])->delete();

        $this->assertSame(2, $actual);
        $this->assertSame([ "c" ], $this->comment_bodies());
    }

    public function test_conditions_can_use_the_alias_placeholder(): void
    {
        $this->comments->where('{alias}.body = ?', "b")->delete();

        $actual = $this->comment_bodies();

        $this->assertSame([ "a", "c" ], $actual);
    }

    public function test_delete_with_empty_array_deletes_nothing(): void
    {
        $actual = $this->comments->where([ 'body' => [] ])->delete();

        $this->assertSame(0, $actual);
        $this->assertSame([ "a", "b", "c" ], $this->comment_bodies());
    }

    public function test_every_record_is_deleted_without_conditions(): void
    {
        $actual = $this->comments->query()->delete();

        $this->assertSame(3, $actual);
    }

    /**
     * @param Closure(Query<Comment>): Query<Comment> $prepare
     */
    #[DataProvider('provide_conditions_that_filter_nothing')]
    public function test_conditions_that_filter_nothing_are_refused_and_nothing_is_deleted(Closure $prepare): void
    {
        $query = $prepare($this->comments->query());

        try {
            $query->delete();

            $this->fail("Expected LogicException");
        } catch (LogicException $e) {
            $this->assertStringContainsString("filter nothing", $e->getMessage());
        }

        $actual = $this->comment_bodies();

        $this->assertSame([ "a", "b", "c" ], $actual);
    }

    /**
     * @return array<string, array{ Closure(Query<Comment>): Query<Comment> }>
     */
    public static function provide_conditions_that_filter_nothing(): array
    {
        return [
            "an empty array" => [ fn(Query $q) => $q->where([]) ],
            "an empty string" => [ fn(Query $q) => $q->where('') ],
            "no argument" => [ fn(Query $q) => $q->where() ],
            "and() with an empty array" => [ fn(Query $q) => $q->and([]) ],
            "a negated column without values" => [ fn(Query $q) => $q->where([ '!comment_id' => [] ]) ],
            "all of the above" => [ fn(Query $q) => $q->where([])->where([ '!comment_id' => [], '!nid' => [] ]) ],
        ];
    }

    /**
     * @param Closure(Query<Comment>): Query<Comment> $prepare
     */
    #[DataProvider('provide_an_empty_array_next_to_a_condition')]
    public function test_an_empty_array_next_to_a_condition_is_accepted(Closure $prepare): void
    {
        $prepare($this->comments->query())->delete();

        $actual = $this->comment_bodies();

        $this->assertSame([ "a", "c" ], $actual);
    }

    /**
     * @return array<string, array{ Closure(Query<Comment>): Query<Comment> }>
     */
    public static function provide_an_empty_array_next_to_a_condition(): array
    {
        return [
            "after" => [ fn(Query $q) => $q->where([ 'body' => "b" ])->where([]) ],
            "before" => [ fn(Query $q) => $q->where([])->where([ 'body' => "b" ]) ],
        ];
    }

    public function test_a_negated_column_without_values_next_to_a_column_is_accepted(): void
    {
        $this->comments->where([ '!comment_id' => [], 'body' => "b" ])->delete();

        $actual = $this->comment_bodies();

        $this->assertSame([ "a", "c" ], $actual);
    }

    /**
     * @param Closure(Query<Comment>): Query<Comment> $prepare
     */
    #[DataProvider('provide_a_grouping_clause')]
    public function test_a_grouping_clause_is_refused_and_nothing_is_deleted(Closure $prepare): void
    {
        $query = $prepare($this->comments->query());

        try {
            $query->delete();

            $this->fail("Expected LogicException");
        } catch (LogicException $e) {
            $this->assertStringContainsString("group() nor having()", $e->getMessage());
        }

        $actual = $this->comment_bodies();

        $this->assertSame([ "a", "b", "c" ], $actual);
    }

    /**
     * @return array<string, array{ Closure(Query<Comment>): Query<Comment> }>
     */
    public static function provide_a_grouping_clause(): array
    {
        return [
            "group()" => [ fn(Query $q) => $q->group('nid') ],
            "having()" => [ fn(Query $q) => $q->having("body = 'a'") ],
            "group() and having()" => [ fn(Query $q) => $q->group('nid')->having('COUNT(*) > 1') ],
        ];
    }

    /**
     * @param Closure(Query<Article>): Query<Article> $prepare
     */
    #[DataProvider('provide_a_query_of_an_inherited_model')]
    public function test_an_inherited_model_is_refused_and_nothing_is_deleted(Closure $prepare): void
    {
        $query = $prepare($this->articles->query());

        try {
            $query->delete();

            $this->fail("Expected LogicException");
        } catch (LogicException $e) {
            $this->assertStringContainsString("parent", $e->getMessage());
        }

        $actual = [ $this->articles->query()->count, $this->articles->parent?->query()->count ];

        $this->assertSame([ 2, 2 ], $actual);
    }

    /**
     * @return array<string, array{ Closure(Query<Article>): Query<Article> }>
     */
    public static function provide_a_query_of_an_inherited_model(): array
    {
        return [
            "without conditions" => [ fn(Query $q) => $q ],
            "with conditions" => [ fn(Query $q) => $q->where([ 'rating' => 1 ]) ],
            "with a join" => [ fn(Query $q) => $q->join(record: Comment::class) ],
        ];
    }

    public function test_the_tables_of_an_inherited_model_can_be_specified_on_mysql(): void
    {
        if ($this->articles->connection->driver_name !== 'mysql') {
            $this->markTestSkipped("MySQL only");
        }

        $node = $this->articles->parent;
        assert($node !== null);

        $this->articles->query()
            ->join(expression: "INNER JOIN {prefix}nodes AS node USING(nid)")
            ->where([ 'rating' => 1 ])
            ->delete('article, node');

        $actual = [
            $this->articles->query()->select('{alias}.nid')->all(PDO::FETCH_COLUMN),
            $node->query()->count,
        ];

        $this->assertEquals([ [ $this->second ], 1 ], $actual);
    }

    /**
     * @return string[]
     */
    private function comment_bodies(): array
    {
        /** @var string[] */
        return $this->comments->query()->select('body')->order('comment_id')->all(PDO::FETCH_COLUMN);
    }
}
