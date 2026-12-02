<?php

use App\Exceptions\OrderException;
use App\Models\Bahan;
use App\Models\Menu;
use App\Models\Pesanan;
use App\Models\Resep;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', config('app.timezone')));
});

afterEach(function () {
    Carbon::setTestNow();
});

function createMenuSizeOrderFixture(string $category = 'Minuman'): array
{
    $creator = User::create([
        'name' => 'Kasir',
        'role' => 'kasir',
        'username' => 'cashier',
        'password' => 'password',
    ]);

    $beans = Bahan::create(['nama' => 'Biji Kopi', 'satuan_dasar' => 'g', 'stok' => 100]);
    $milk = Bahan::create(['nama' => 'Susu', 'satuan_dasar' => 'ml', 'stok' => 1000]);
    $cups = Bahan::create(['nama' => 'Gelas', 'satuan_dasar' => 'pcs', 'stok' => 10]);
    $menu = Menu::create([
        'nama' => 'Latte',
        'kategori' => $category,
        'harga' => 28000,
        'aktif' => true,
    ]);

    Resep::create(['menu_id' => $menu->id, 'bahan_id' => $beans->id, 'takaran' => 10]);
    Resep::create(['menu_id' => $menu->id, 'bahan_id' => $milk->id, 'takaran' => 100]);
    Resep::create(['menu_id' => $menu->id, 'bahan_id' => $cups->id, 'takaran' => 1]);

    return compact('creator', 'beans', 'milk', 'cups', 'menu');
}

it('charges Large price and consumes 1.5x g and ml while keeping pcs unchanged', function () {
    $fixture = createMenuSizeOrderFixture();

    $order = app(OrderService::class)->createOrder(
        [$fixture['menu']->id => ['reguler' => 1, 'large' => 1]],
        1,
        'tunai',
        $fixture['creator'],
    );

    expect($order->subtotal)->toBe(61000)
        ->and($order->service)->toBe(3050)
        ->and($order->pajak)->toBe(6405)
        ->and($order->total)->toBe(70455)
        ->and((float) $fixture['beans']->fresh()->stok)->toBe(75.0)
        ->and((float) $fixture['milk']->fresh()->stok)->toBe(750.0)
        ->and((float) $fixture['cups']->fresh()->stok)->toBe(8.0)
        ->and($order->detail()->orderBy('ukuran')->pluck('ukuran')->all())->toBe(['large', 'reguler'])
        ->and($order->detail()->where('ukuran', 'large')->value('harga_satuan'))->toBe(33000);
});

it('rejects Large orders outside the Minuman category without changing stock', function () {
    $fixture = createMenuSizeOrderFixture('Makanan');

    expect(fn () => app(OrderService::class)->createOrder(
        [$fixture['menu']->id => ['large' => 1]],
        1,
        'tunai',
        $fixture['creator'],
    ))->toThrow(OrderException::class, 'Ukuran Large hanya tersedia');

    expect($fixture['beans']->fresh()->stok)->toBe('100.000')
        ->and($fixture['menu']->fresh()->exists)->toBeTrue()
        ->and(\App\Models\Pesanan::count())->toBe(0);
});

it('rejects Large orders when the scaled recipe quantity is unavailable', function () {
    $fixture = createMenuSizeOrderFixture();
    $fixture['beans']->update(['stok' => 14.999]);

    expect(fn () => app(OrderService::class)->createOrder(
        [$fixture['menu']->id => ['large' => 1]],
        1,
        'tunai',
        $fixture['creator'],
    ))->toThrow(OrderException::class, 'Stok tidak cukup');

    expect($fixture['beans']->fresh()->stok)->toBe('14.999')
        ->and(Pesanan::count())->toBe(0);
});

it('accepts nested size quantities from the cashier form and prints the selected size', function () {
    $fixture = createMenuSizeOrderFixture();

    $this->actingAs($fixture['creator'])
        ->post(route('kasir.orders.store'), [
            'table_number' => 1,
            'payment_method' => 'tunai',
            'items' => [$fixture['menu']->id => ['reguler' => 0, 'large' => 1]],
        ])
        ->assertRedirect();

    $order = Pesanan::firstOrFail();

    expect($order->subtotal)->toBe(33000);

    $this->get(route('kasir.orders.receipt', $order))
        ->assertOk()
        ->assertSee('Latte (Large)')
        ->assertSee('Rp33.000');
});
