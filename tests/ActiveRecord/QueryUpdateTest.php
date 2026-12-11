<?php

namespace Test\ICanBoogie\ActiveRecord;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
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
final class QueryUpdateTest extends DbTestCase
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

    public function test_update_the_records_matching_the_conditions(): void
    {
        $actual = $this->comments->where([ 'nid' => $this->first ])->update([ 'nid' => $this->second ]);

        $this->assertSame(2, $actual);
        $this->assertSame(
            [ "a" => $this->second, "b" => $this->second, "c" => $this->second ],
            $this->comment_nids()
        );
    }

    public function test_the_other_records_are_left_as_they_are(): void
    {
        $this->comments->where([ 'body' => "b" ])->update([ 'nid' => $this->second ]);

        $actual = $this->comment_nids();

        $this->assertSame([ "a" => $this->first, "b" => $this->second, "c" => $this->second ], $actual);
    }

    public function test_update_with_empty_array_updates_nothing(): void
    {
        $actual = $this->comments->where([ 'body' => [] ])->update([ 'nid' => $this->second ]);

        $this->assertSame(0, $actual);
        $this->assertSame([ "a" => $this->first, "b" => $this->first, "c" => $this->second ], $this->comment_nids());
    }

    public function test_every_record_is_updated_without_conditions(): void
    {
        $actual = $this->comments->query()->update([ 'body' => "z" ]);

        $this->assertSame(3, $actual);
    }

    /**
     * @param Closure(Query<Comment>): Query<Comment> $prepare
     */
    #[DataProvider('provide_conditions_that_filter_nothing')]
    public function test_conditions_that_filter_nothing_are_refused_and_nothing_is_updated(Closure $prepare): void
    {
        $query = $prepare($this->comments->query());

        try {
            $query->update([ 'nid' => $this->second ]);

            $this->fail("Expected LogicException");
        } catch (LogicException $e) {
            $this->assertStringContainsString("filter nothing", $e->getMessage());
        }

        $actual = $this->comment_nids();

        $this->assertSame([ "a" => $this->first, "b" => $this->first, "c" => $this->second ], $actual);
    }

    /**
     * @return array<string, array{ Closure(Query<Comment>): Query<Comment> }>
     */
    public static function provide_conditions_that_filter_nothing(): array
    {
        return [
            "an empty array" => [ fn(Query $q) => $q->where([]) ],
            "a negated column without values" => [ fn(Query $q) => $q->where([ '!comment_id' => [] ]) ],
        ];
    }

    public function test_conditions_can_use_the_alias_placeholder(): void
    {
        $this->comments->where('{alias}.body = ?', "c")->update([ 'nid' => $this->first ]);

        $actual = $this->comment_nids();

        $this->assertSame([ "a" => $this->first, "b" => $this->first, "c" => $this->first ], $actual);
    }

    public function test_values_are_cast_for_the_database(): void
    {
        $date = new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC'));

        $this->articles->where([ 'nid' => $this->first ])->update([ 'date' => $date, 'rating' => null ]);

        $actual = $this->articles->query()
            ->select('date, rating')
            ->where([ 'nid' => $this->first ])
            ->one(PDO::FETCH_ASSOC);
        $this->assertSame([ 'date' => '2026-01-02 03:04:05', 'rating' => null ], $actual);
    }

    /**
     * @param Closure(Query<Comment>): Query<Comment> $prepare
     */
    #[DataProvider('provide_an_unsupported_clause')]
    public function test_an_unsupported_clause_is_refused(Closure $prepare): void
    {
        $query = $prepare($this->comments->query());

        $this->expectException(LogicException::class);

        $query->update([ 'body' => "z" ]);
    }

    /**
     * @return array<string, array{ Closure(Query<Comment>): Query<Comment> }>
     */
    public static function provide_an_unsupported_clause(): array
    {
        return [
            "join()" => [ fn(Query $q) => $q->join(record: Article::class) ],
            "group()" => [ fn(Query $q) => $q->group('nid') ],
            "having()" => [ fn(Query $q) => $q->having('COUNT(*) > 1') ],
            "order()" => [ fn(Query $q) => $q->order('body') ],
            "skip()" => [ fn(Query $q) => $q->skip(1) ],
            "take()" => [ fn(Query $q) => $q->take(1) ],
            "take(0)" => [ fn(Query $q) => $q->take(0) ],
        ];
    }

    public function test_conditions_with_named_placeholders_are_refused(): void
    {
        $query = $this->comments->where('body = :body', [ ':body' => "a" ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("named placeholders in conditions");

        $query->update([ 'body' => "z" ]);
    }

    public function test_limits_that_were_removed_are_accepted(): void
    {
        $actual = $this->comments->query()->take(1)->take(null)->skip(0)->update([ 'body' => "z" ]);

        $this->assertSame(3, $actual);
    }

    public function test_an_update_without_values_is_refused(): void
    {
        $this->expectException(LogicException::class);

        $this->comments->query()->update([]);
    }

    public function test_an_unknown_column_is_refused_and_nothing_is_updated(): void
    {
        try {
            $this->comments->query()->update([ 'body' => "z", 'unknown' => 1 ]);

            $this->fail("Expected LogicException");
        } catch (LogicException $e) {
            $this->assertStringContainsString("`unknown`", $e->getMessage());
        }

        $actual = $this->comment_nids();

        $this->assertSame([ "a", "b", "c" ], array_keys($actual));
    }

    public function test_the_columns_of_an_inherited_model_can_be_updated(): void
    {
        $this->articles->where([ 'nid' => $this->first ])->update([ 'body' => "z" ]);

        $actual = $this->articles->query()->select('body')->where([ 'nid' => $this->first ])->rc;

        $this->assertSame("z", $actual);
    }

    public function test_a_column_of_a_parent_model_is_refused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("`title`");

        $this->articles->query()->update([ 'title' => "z" ]);
    }

    public function test_only_the_first_of_two_claims_updates_the_record(): void
    {
        $id = $this->comments->query()->select('comment_id')->where([ 'body' => "a" ])->rc;

        $first = $this->comments->where([ 'comment_id' => $id, 'body' => "a" ])->update([ 'body' => "claimed" ]);
        $second = $this->comments->where([ 'comment_id' => $id, 'body' => "a" ])->update([ 'body' => "claimed" ]);

        $this->assertSame(1, $first);
        $this->assertSame(0, $second);
        $this->assertSame([ "claimed", "b", "c" ], array_keys($this->comment_nids()));
    }

    /**
     * @return array<string, int>
     *     Where _key_ is the body of a comment and _value_ the identifier of its article.
     */
    private function comment_nids(): array
    {
        /** @var array<string, int|string> $pairs */
        $pairs = $this->comments->query()->select('body, nid')->order('comment_id')->pairs;

        return array_map(intval(...), $pairs);
    }
}
