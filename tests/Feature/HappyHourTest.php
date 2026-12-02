<?php

use App\Models\Bahan;
use App\Models\Menu;
use App\Models\Pesanan;
use App\Models\Resep;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

function createHappyHourFixture(): array
{
    $creator = User::create([
        'name' => 'Kasir Promo',
        'role' => 'kasir',
        'username' => 'cashier-promo',
        'password' => 'password',
    ]);

    $coffee = Bahan::create(['nama' => 'Biji Kopi Promo', 'satuan_dasar' => 'g', 'stok' => 1000]);
    $bread = Bahan::create(['nama' => 'Roti Promo', 'satuan_dasar' => 'pcs', 'stok' => 1000]);
    $drink = Menu::create([
        'nama' => 'Kopi Large Promo',
        'kategori' => ' Minuman ',
        'harga' => 10000,
        'aktif' => true,
    ]);
    $food = Menu::create([
        'nama' => 'Roti Promo',
        'kategori' => 'Makanan',
        'harga' => 5000,
        'aktif' => true,
    ]);

    Resep::create(['menu_id' => $drink->id, 'bahan_id' => $coffee->id, 'takaran' => 10]);
    Resep::create(['menu_id' => $food->id, 'bahan_id' => $bread->id, 'takaran' => 1]);

    return compact('creator', 'drink', 'food');
}

it('discounts drink items during Happy Hour and calculates service and tax from the discounted subtotal', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 14:00:00', config('app.timezone')));
    $fixture = createHappyHourFixture();

    $this->actingAs($fixture['creator'])
        ->get(route('kasir.orders.create'))
        ->assertOk()
        ->assertSee('Happy Hour −20%')
        ->assertSee('Rp12.000');

    $order = app(OrderService::class)->createOrder(
        [
            $fixture['drink']->id => ['large' => 1],
            $fixture['food']->id => ['reguler' => 1],
        ],
        1,
        'tunai',
        $fixture['creator'],
    );

    $drinkDetail = $order->detail()->where('menu_id', $fixture['drink']->id)->firstOrFail();
    $foodDetail = $order->detail()->where('menu_id', $fixture['food']->id)->firstOrFail();

    expect($order->subtotal)->toBe(17000)
        ->and($order->service)->toBe(850)
        ->and($order->pajak)->toBe(1785)
        ->and($order->total)->toBe(19635)
        ->and($drinkDetail->harga_satuan)->toBe(15000)
        ->and($drinkDetail->diskon)->toBe(3000)
        ->and($drinkDetail->total_baris)->toBe(12000)
        ->and($foodDetail->diskon)->toBe(0);

    $this->get(route('kasir.orders.receipt', $order))
        ->assertOk()
        ->assertSee('Subtotal sebelum promo')
        ->assertSee('Happy Hour (20%)')
        ->assertSee('-Rp3.000')
        ->assertSee('Rp17.000');
});

it('includes 14:00 and 15:59:59 but excludes times before 14:00 and from 16:00', function () {
    $orders = app(OrderService::class);
    $timezone = config('app.timezone');

    expect($orders->isHappyHour(Carbon::parse('2026-12-02 13:59:59', $timezone)))->toBeFalse()
        ->and($orders->isHappyHour(Carbon::parse('2026-12-02 14:00:00', $timezone)))->toBeTrue()
        ->and($orders->isHappyHour(Carbon::parse('2026-12-02 15:59:59', $timezone)))->toBeTrue()
        ->and($orders->isHappyHour(Carbon::parse('2026-12-02 16:00:00', $timezone)))->toBeFalse();
});

it('does not apply the discount outside Happy Hour', function () {
    $fixture = createHappyHourFixture();
    $timezone = config('app.timezone');

    foreach (['13:59:59', '16:00:00'] as $time) {
        Carbon::setTestNow(Carbon::parse("2026-12-02 {$time}", $timezone));

        $order = app(OrderService::class)->createOrder(
            [$fixture['drink']->id => ['reguler' => 1]],
            1,
            'tunai',
            $fixture['creator'],
        );

        expect($order->subtotal)->toBe(10000)
            ->and($order->detail()->value('diskon'))->toBe(0);
    }

    expect(Pesanan::count())->toBe(2);
});
