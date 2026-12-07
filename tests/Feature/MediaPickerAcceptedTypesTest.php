<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Miran\Mksine\Filament\Forms\Components\MediaPicker;
use Miran\Mksine\Livewire\MediaPickerModal;
use Miran\Mksine\Support\MediaMime;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

function mediaPickerViewer(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('ViewAny:Media', 'web'));

    return $user;
}

function openMediaPickerWithTypes(array $acceptedFileTypes): Testable
{
    return Livewire::actingAs(mediaPickerViewer())
        ->test(MediaPickerModal::class)
        ->call('open', 'data.image', false, $acceptedFileTypes);
}

it('keeps only string types when the browser sends a number among them', function (): void {
    openMediaPickerWithTypes(['image/*', 5, '', ['video/*'], null])
        ->assertOk()
        ->assertSet('acceptedFileTypes', ['image/*'])
        ->assertViewHas('fileTypes', fn (array $fileTypes): bool => array_key_exists('image/', $fileTypes)
            && ! array_key_exists('video/', $fileTypes));
});

it('falls back to images when no sent type is usable', function (): void {
    openMediaPickerWithTypes([5, 7])
        ->assertOk()
        ->assertSet('acceptedFileTypes', ['image/*']);
});

it('keeps an explicit empty list as any type', function (): void {
    openMediaPickerWithTypes([])
        ->assertOk()
        ->assertSet('acceptedFileTypes', []);
});

it('skips non-string patterns when matching a family', function (): void {
    expect(MediaMime::acceptsFamily([5, 'video/*'], 'video/'))->toBeTrue()
        ->and(MediaMime::acceptsFamily([5], 'image/'))->toBeFalse()
        ->and(MediaMime::matches('image/png', [5, 'image/*']))->toBeTrue();
});

it('sends the field types to the browser as a plain list of strings', function (): void {
    $field = MediaPicker::make('image')->acceptedFileTypes(['image/png' => 'image/png', 'logo' => 1, 3 => ' image/webp ']);

    expect($field->getAcceptedFileTypes())->toBe(['image/png', 'image/webp']);
});
