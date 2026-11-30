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

        $this->assertSame(2, $actual->affected_rows);
        $this->assertSame([ "c" ], $this->comment_bodies());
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
     * @return string[]
     */
    private function comment_bodies(): array
    {
        /** @var string[] */
        return $this->comments->query()->select('body')->order('comment_id')->all(PDO::FETCH_COLUMN);
    }
}
