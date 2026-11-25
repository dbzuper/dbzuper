<?php

use App\Database\Admin\DefinitionRewriter;

function rw(string $sql, string $old = 'shop', array $objects = ['orders']): array
{
    $r = DefinitionRewriter::rewrite($sql, $old, 'shop_v2', $objects, 'mysql');

    return [$r->sql, $r->changed, $r->ambiguous];
}

it('rewrites quoted qualifiers', function () {
    expect(rw('select * from `shop`.`orders`'))->toBe(['select * from `shop_v2`.`orders`', true, []]);
});

it('rewrites bare qualifiers', function () {
    expect(rw('select * from shop.orders o'))->toBe(['select * from `shop_v2`.orders o', true, []]);
});

it('rewrites mixed and spaced qualifiers preserving the rest byte for byte', function () {
    expect(rw("select 1  from `shop` . orders\n where x=1"))
        ->toBe(["select 1  from `shop_v2` . orders\n where x=1", true, []]);
});

it('leaves strings and comments alone', function () {
    expect(rw("select 'shop.orders'"))->toBe(["select 'shop.orders'", false, []]);
    expect(rw("-- shop.orders\nselect 1"))->toBe(["-- shop.orders\nselect 1", false, []]);
    expect(rw('/* shop.orders */ select 1'))->toBe(['/* shop.orders */ select 1', false, []]);
});

it('flags alias-like qualifiers as ambiguous', function () {
    expect(rw('from customers shop where shop.id = 1'))
        ->toBe(['from customers shop where shop.id = 1', false, ['shop.id', 'shop (used as a name)']]);
});

it('does not rewrite trigger NEW references', function () {
    expect(rw('set NEW.total = 1', 'NEW', ['orders']))->toBe(['set NEW.total = 1', false, ['NEW.total']]);
});

it('matches case exactly', function () {
    expect(rw('select * from shop.orders', 'Shop'))->toBe(['select * from shop.orders', false, []]);
});

it('skips old as the table or column part of a qualified name', function () {
    // Changed by the whole-branch review: a middle part (`x.shop.orders`) is another database's table, not ambiguous.
    expect(rw('select x.shop.orders from t'))->toBe(['select x.shop.orders from t', false, []]);
    expect(rw('select t.shop from t'))->toBe(['select t.shop from t', false, []]);
});

it('deduplicates ambiguous snippets and handles mixed content', function () {
    [$sql, $changed, $amb] = rw('select shop.id, shop.id, shop.orders.id from shop.orders');
    expect($changed)->toBeTrue()
        ->and($amb)->toBe(['shop.id'])
        ->and($sql)->toBe('select shop.id, shop.id, `shop_v2`.orders.id from `shop_v2`.orders');
});

it('leaves the whole definition alone when old is used as an alias or table name', function () {
    expect(rw('from t shop where shop.orders = 1'))
        ->toBe(['from t shop where shop.orders = 1', false, ['shop.orders', 'shop (used as a name)']]);
    expect(rw('select shop.orders from shop'))
        ->toBe(['select shop.orders from shop', false, ['shop.orders', 'shop (used as a name)']]);
    expect(rw('select 1 from t as shop where shop.orders = 1')[1])->toBeFalse();
});

it('still rewrites when every occurrence is a qualifier', function () {
    expect(rw('select `shop`.`orders` from `shop`.`orders`'))
        ->toBe(['select `shop_v2`.`orders` from `shop_v2`.`orders`', true, []]);
});

it('reports a comment inside the qualifier as ambiguous', function () {
    expect(rw('select * from shop /*c*/ . orders'))
        ->toBe(['select * from shop /*c*/ . orders', false, ['shop.orders']]);
});

it('handles escaped backticks and mixed quoting', function () {
    expect(rw('select * from `sh``op`.orders', 'sh`op'))->toBe(['select * from `shop_v2`.orders', true, []]);
    $r = DefinitionRewriter::rewrite('select * from shop.orders', 'shop', 'a`b', ['orders'], 'mysql');
    expect($r->sql)->toBe('select * from `a``b`.orders');
    expect(rw('select * from `shop`.orders'))->toBe(['select * from `shop_v2`.orders', true, []]);
});

it('reports shop.* as ambiguous', function () {
    expect(rw('select shop.* from t'))->toBe(['select shop.* from t', false, ['shop.*']]);
});

it('rewrites a view with a column named like the database', function () {
    expect(rw('select `shop`.`orders`.`shop` AS `shop` from `shop`.`orders`'))
        ->toBe(['select `shop_v2`.`orders`.`shop` AS `shop` from `shop_v2`.`orders`', true, []]);
});

it('rewrites a database with a table named like it', function () {
    expect(rw('select `blog`.`blog`.`id` AS `id` from `blog`.`blog`', 'blog', ['blog']))
        ->toBe(['select `shop_v2`.`blog`.`id` AS `id` from `shop_v2`.`blog`', true, []]);
    // In a body, too: the table may be named bare.
    expect(rw('insert into blog (id) select id from blog.blog', 'blog', ['blog']))
        ->toBe(['insert into blog (id) select id from `shop_v2`.blog', true, []]);
});

it('still rewrites sure qualifiers when old is also an alias, and reports the two-part ones', function () {
    expect(rw('select shop.orders, shop.orders.id, shop.f(1) from shop.orders shop', 'shop', ['orders', 'f']))
        ->toBe(['select shop.orders, `shop_v2`.orders.id, `shop_v2`.f(1) from `shop_v2`.orders shop', true, ['shop.orders', 'shop (used as a name)']]);
});

it('treats a two-part name as ambiguous when a table named old is in scope', function () {
    expect(rw('select shop.orders from x.shop'))
        ->toBe(['select shop.orders from x.shop', false, ['shop.orders', 'shop (used as a name)']]);
});

it('does not read FROM inside a function call as a table reference', function () {
    expect(rw('select extract(year from shop.orders) from t shop'))
        ->toBe(['select extract(year from shop.orders) from t shop', false, ['shop.orders', 'shop (used as a name)']]);
    expect(rw("select trim(leading 'x' from shop.orders) from t shop"))
        ->toBe(["select trim(leading 'x' from shop.orders) from t shop", false, ['shop.orders', 'shop (used as a name)']]);
    // A column named like the database inside EXTRACT does not put a table named old in scope.
    expect(rw('select extract(year from t.shop) from shop.orders t'))
        ->toBe(['select extract(year from t.shop) from `shop_v2`.orders t', true, []]);
});

it('still reads FROM inside a parenthesised subquery as a table reference', function () {
    expect(rw('select (select 1 from shop.orders) from t shop'))
        ->toBe(['select (select 1 from `shop_v2`.orders) from t shop', true, []]);
    expect(rw('select 1 from t shop where exists (select 1 from x where y in (select 1 from shop.orders))'))
        ->toBe(['select 1 from t shop where exists (select 1 from x where y in (select 1 from `shop_v2`.orders))', true, []]);
});

it('sees a table named old in a comma-joined table list', function () {
    expect(rw('select shop.orders from t, x.shop'))
        ->toBe(['select shop.orders from t, x.shop', false, ['shop.orders', 'shop (used as a name)']]);
    expect(rw('select shop.orders from t join u on u.id = t.id, x.shop'))
        ->toBe(['select shop.orders from t join u on u.id = t.id, x.shop', false, ['shop.orders', 'shop (used as a name)']]);
    expect(rw('update t, x.shop set shop.orders = 1'))
        ->toBe(['update t, x.shop set shop.orders = 1', false, ['shop.orders', 'shop (used as a name)']]);
});

it('rewrites a qualifier after a comma in a table list as a sure reference', function () {
    expect(rw('select shop.id from t shop, shop.orders o'))
        ->toBe(['select shop.id from t shop, `shop_v2`.orders o', true, ['shop.id', 'shop (used as a name)']]);
});

it('does not treat commas outside a table list as table references', function () {
    // Select list, SET list and SELECT ... INTO variables.
    expect(rw('select x.shop, shop.orders.id from shop.orders'))
        ->toBe(['select x.shop, `shop_v2`.orders.id from `shop_v2`.orders', true, []]);
    expect(rw('update shop.orders set a = 1, b = x.shop'))
        ->toBe(['update `shop_v2`.orders set a = 1, b = x.shop', true, []]);
    expect(rw('select a, b into v1, x.shop from shop.orders'))
        ->toBe(['select a, b into v1, x.shop from `shop_v2`.orders', true, []]);
});
