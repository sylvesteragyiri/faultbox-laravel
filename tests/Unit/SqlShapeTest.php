<?php

namespace Faultbox\Laravel\Tests\Unit;

use Faultbox\Laravel\Support\SqlShape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqlShapeTest extends TestCase
{
    public static function statements(): array
    {
        return [
            'placeholders stay' => ['mysql', 'select * from `users` where `id` = ?', 'select * from `users` where `id` = ?'],
            'numbers' => ['mysql', 'select * from t2 where a2 = 5 and b in (1.5e-3, 0x1F, .5) limit 10', 'select * from t2 where a2 = ? and b in (?) limit ?'],
            'whitespace' => ['sqlite', "select *\n\t from  a ", 'select * from a'],
            'lists' => ['mysql', 'select 1 from a where b in (?, ?,?) and c in (1)', 'select ? from a where b in (?) and c in (?)'],
            'rows' => ['mysql', 'insert into a (b, c) values (?, now()), (?, now()), (?, now())', 'insert into a (b, c) values (?, now())'],
            'case' => ['mysql', "update a set b = case when id = 1 then 'x' when id = 2 then 'y' else b end", 'update a set b = case when id = ? then ? else b end'],
            'named placeholders' => ['pgsql', 'select a::text from b where c = :name', 'select a::text from b where c = ?'],
            'postgres placeholders' => ['pgsql', 'select a from b where c = $1', 'select a from b where c = $1'],

            'mysql backslash' => ['mysql', "select * from a where b = 'it\\'s hunter2' and c = 1", 'select * from a where b = ? and c = ?'],
            'mysql double quotes' => ['mysql', 'select * from a where b = "hunter2" and c = 1', 'select * from a where b = ? and c = ?'],
            'mysql comments' => ['mysql', "select a # hunter2\n, b -- hunter2\n from /* hunter2 */ c", 'select a , b from c'],
            'mysql minus minus' => ['mysql', 'select a from b where c = 5--1', 'select a from b where c = ?--?'],
            'postgres backslash' => ['pgsql', "select * from a where b = 'C:\\' and c = 'hunter2'", 'select * from a where b = ? and c = ?'],
            'postgres escape string' => ['pgsql', "select * from a where b = E'it\\'s hunter2' and c = 1", 'select * from a where b = ? and c = ?'],
            'postgres dollar quotes' => ['pgsql', "select \$\$it's hunter2\$\$, \$t\$a\$\$hunter2\$t\$ from a", 'select ?, ? from a'],
            'postgres nested comment' => ['pgsql', 'select a /* b /* c */ hunter2 */ from d', 'select a from d'],
            'quoted names' => ['pgsql', 'select "u"."id" from "users" as "u"', 'select "u"."id" from "users" as "u"'],
            'quoted free text' => ['sqlite', 'select * from a where b = "hunter2@example.com"', 'select * from a where b = ?'],
            'sql server' => ['sqlsrv', "select top 5 * from [Order Lines] where a = N'hunter2'", 'select top ? * from [Order Lines] where a = ?'],
            'doubled quote' => ['sqlite', "select * from a where b = 'it''s hunter2'", 'select * from a where b = ?'],
            'never ends' => ['sqlite', "select * from a where b = 'hunter2", 'select * from a where b = ?'],
            'ends in a backslash' => ['mysql', "select * from a where b = 'hunter2\\", 'select * from a where b = ?'],

            'mongodb' => ['mongodb', 'db.users.find({"email":"hunter2"})', '(other)'],
            'mongodb json' => ['mongodb', '{"find":"hunter2"}', '(other)'],
            'another sql database' => ['oracle', "select * from a where b = 'hunter2'", 'select * from a where b = ?'],
            'empty' => ['mysql', ' /* hunter2 */ ', '(other)'],
        ];
    }

    #[DataProvider('statements')]
    public function test_values_are_taken_out(string $driver, string $sql, string $shape): void
    {
        $this->assertSame($shape, SqlShape::of($sql, $driver));
        $this->assertSame($shape, SqlShape::of($shape, $driver), 'a shape is its own shape');
    }

    public function test_large_statements_are_cut_without_leaking(): void
    {
        $rows = static fn (int $n) => 'insert into a (b, c) values ' . implode(', ', array_map(static fn (int $i) => "('hunter2 " . str_repeat('x', $i % 7) . "', $i)", range(1, $n)));
        $this->assertSame('insert into a (b, c) values (?)', SqlShape::of($rows(20_000), 'mysql'));
        $this->assertSame('insert into a (b, c) values (?)', SqlShape::of($rows(20_001), 'pgsql'));

        $wide = 'select ' . implode(', ', array_map(static fn (int $i) => "`größe_$i`", range(1, 900))) . ' from a';
        $shape = SqlShape::of($wide, 'mysql');
        $this->assertLessThanOrEqual(SqlShape::MAX_BYTES, strlen($shape));
        $this->assertTrue(mb_check_encoding($shape, 'UTF-8'));
        $this->assertTrue(mb_check_encoding(SqlShape::of("select \xff from a", 'mysql'), 'UTF-8'));
    }
}
