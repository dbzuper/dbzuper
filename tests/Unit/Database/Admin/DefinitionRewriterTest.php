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

it('treats a middle part as ambiguous', function () {
    expect(rw('select x.shop.orders from t'))->toBe(['select x.shop.orders from t', false, ['shop.orders']]);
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
