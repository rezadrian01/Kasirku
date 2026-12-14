<?php

use App\Models\Category;
use App\Models\Product;

test('customer menu renders products and categories', function () {
    $category = Category::factory()->create();
    Product::factory()->count(3)->create(['category_id' => $category->id]);

    $response = $this->get('/');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('customer/index')
        ->has('products', 3)
        ->has('categories', 1)
    );
});

test('customer menu search filters by product name', function () {
    Product::factory()->create(['name' => 'Nasi Goreng']);
    Product::factory()->create(['name' => 'Es Teh']);

    $response = $this->get('/?search=Nasi');

    $response->assertInertia(fn ($page) => $page
        ->has('products', 1)
        ->where('products.0.name', 'Nasi Goreng')
    );
});

test('infinite scroll requests beyond page 1 return json', function () {
    Product::factory()->count(15)->create();

    $response = $this->get('/?page=2', ['X-Requested-With' => 'XMLHttpRequest']);

    $response->assertOk();
    $response->assertJsonStructure(['products', 'pagination']);
});

test('menu search returns the first page of matches as JSON, even past the first page of all products', function () {
    Product::factory()->create(['name' => 'Kopi Susu']);
    Product::factory()->count(15)->create(); // newer products push Kopi Susu off page 1

    $response = $this->getJson('/?page=1&search=Kopi', ['X-Requested-With' => 'XMLHttpRequest']);

    $response->assertOk();
    expect(collect($response->json('products'))->pluck('name')->all())->toBe(['Kopi Susu']);
    expect($response->json('pagination.has_more_pages'))->toBeFalse();
});
