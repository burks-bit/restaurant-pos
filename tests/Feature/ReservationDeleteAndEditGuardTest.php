<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class ReservationDeleteAndEditGuardTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    private function reservationWithDeposit(User $cashier, string $status = 'pending'): array
    {
        $this->seedPaymentMethods();
        $shift = $this->makeShift();
        $reservation = $this->makeReservation(3000);
        $reservation->update(['status' => $status]);
        $order = $this->makeRsvpOrder($cashier, $shift, $reservation, 3000);

        return [$reservation, $order];
    }

    public function test_user_with_permission_deletes_reservation_and_deposit_and_it_is_audited(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_FRONTDOOR, 'void_rsvp' => true]);
        [$reservation, $order] = $this->reservationWithDeposit($user);
        $paymentId = $order->payments()->value('id');

        $this->actingAs($user)
            ->from('/frontdoor/reservations')
            ->delete("/frontdoor/reservations/{$reservation->id}")
            ->assertSessionHas('success', 'Reservation and related orders deleted.');

        $this->assertFalse(Reservation::whereKey($reservation->id)->exists());
        $this->assertFalse(Order::whereKey($order->id)->exists());
        $this->assertFalse(OrderPayment::whereKey($paymentId)->exists());

        foreach ([[Reservation::class, $reservation->id], [Order::class, $order->id], [OrderPayment::class, $paymentId]] as [$class, $id]) {
            $this->assertTrue(
                AuditLog::where('event', 'deleted')
                    ->where('auditable_type', (new $class)->getMorphClass())
                    ->where('auditable_id', $id)
                    ->where('user_id', $user->id)
                    ->exists(),
                "Missing delete audit for {$class} #{$id}"
            );
        }
    }

    public function test_user_without_permission_cannot_delete(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_FRONTDOOR, 'void_rsvp' => false]);
        [$reservation] = $this->reservationWithDeposit($user);

        $this->actingAs($user)
            ->from('/frontdoor/reservations')
            ->delete("/frontdoor/reservations/{$reservation->id}")
            ->assertSessionHas('error', 'You are not allowed to delete reservations.');

        $this->assertTrue(Reservation::whereKey($reservation->id)->exists());
    }

    public function test_seated_reservation_cannot_be_deleted_or_edited(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_FRONTDOOR, 'void_rsvp' => true]);
        [$reservation] = $this->reservationWithDeposit($user, 'seated');

        $this->actingAs($user)
            ->from('/frontdoor/reservations')
            ->delete("/frontdoor/reservations/{$reservation->id}")
            ->assertSessionHas('error', 'Only pending or confirmed reservations can be deleted.');

        $this->actingAs($user)
            ->from('/frontdoor/reservations')
            ->put("/frontdoor/reservations/{$reservation->id}", ['name' => 'Changed'])
            ->assertSessionHas('error', 'A seated reservation can no longer be edited.');

        $fresh = $reservation->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('Test Reservation', $fresh->name);
    }

    public function test_admin_can_grant_delete_permission_from_users_page(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $staff = User::factory()->create(['role' => User::ROLE_FRONTDOOR, 'void_rsvp' => false]);

        $this->actingAs($admin)->put("/admin/users/{$staff->id}", [
            'name' => $staff->name,
            'email' => $staff->email,
            'role' => User::ROLE_FRONTDOOR,
            'void_rsvp' => true,
        ])->assertSessionHas('success');

        $this->assertTrue($staff->fresh()->void_rsvp);

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'New Front Desk',
            'email' => 'new-frontdesk-' . uniqid() . '@example.test',
            'password' => 'secret123',
            'role' => User::ROLE_FRONTDOOR,
            'void_rsvp' => true,
        ])->assertSessionHas('success');

        $this->assertTrue(User::where('name', 'New Front Desk')->latest('id')->first()->void_rsvp);
    }
}
