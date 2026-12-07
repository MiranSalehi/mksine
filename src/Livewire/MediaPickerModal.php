<?php

declare(strict_types=1);

namespace Miran\Mksine\Livewire;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Miran\Mksine\Core\Updater\SuperAdminGate;
use Miran\Mksine\Models\Media;
use Miran\Mksine\Support\MediaMime;
use Miran\Mksine\Support\MediaStoragePath;
use Miran\Mksine\Support\SvgSafety;
use Miran\Mksine\Support\UploadLimits;

class MediaPickerModal extends Component
{
    use WithFileUploads;
    use WithPagination;

    public bool $isOpen = false;

    public string $statePath = '';

    public bool $multiple = false;

    /**
     * Only {@see open()} sets this, after normalising it; the browser cannot write it directly.
     *
     * @var list<string>
     */
    #[Locked]
    public array $acceptedFileTypes = ['image/*'];

    public array $selectedIds = [];

    public string $search = '';

    public string $typeFilter = '';

    public $uploadedFiles = [];

    public ?int $detailMediaId = null;

    /**
     * Whether the current user may browse the media library.
     *
     * The picker is rendered on every panel page, so an unauthorised user must get an
     * inert modal rather than a 403 that takes the whole page down. Action methods
     * authorise strictly; {@see render()} only consults this.
     */
    public function canBrowseMedia(): bool
    {
        return $this->allowsMediaAbility('viewAny');
    }

    protected function authorizeMediaAbility(string $ability): void
    {
        if (! $this->allowsMediaAbility($ability)) {
            throw new AuthorizationException;
        }
    }

    /**
     * Installs that have not published a Media policy have no permission model to consult;
     * falling back to deny would break the picker for every non-super-admin. In that case
     * reaching a panel page remains the only available gate, which is the pre-existing
     * behaviour — with a policy present the policy decides.
     */
    protected function allowsMediaAbility(string $ability): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        // Shield's super-admin `Gate::before` is registered by the panel plugin, so it is
        // absent outside a panel request. Check the role directly instead of locking a
        // Super Admin out of the picker.
        if (SuperAdminGate::check($user)) {
            return true;
        }

        if (Gate::getPolicyFor(Media::class) === null) {
            return true;
        }

        return Gate::forUser($user)->allows($ability, Media::class);
    }

    #[On('openMediaPicker')]
    public function open(string $statePath, bool $multiple = false, array $acceptedFileTypes = ['image/*'], array $currentSelection = []): void
    {
        $this->authorizeMediaAbility('viewAny');

        $this->statePath = $statePath;
        $this->multiple = $multiple;
        $this->acceptedFileTypes = $this->normalizeAcceptedFileTypes($acceptedFileTypes);
        $this->selectedIds = $currentSelection;
        $this->search = '';
        $this->typeFilter = '';
        $this->uploadedFiles = [];
        $this->detailMediaId = $currentSelection !== [] ? (int) $currentSelection[0] : null;
        $this->resetPage();
        $this->isOpen = true;
    }

    /**
     * Keep only non-empty string patterns from the browser. An explicit empty list still
     * means "any type"; a list whose entries were all invalid falls back to images.
     *
     * @param  array<array-key, mixed>  $acceptedFileTypes
     * @return list<string>
     */
    protected function normalizeAcceptedFileTypes(array $acceptedFileTypes): array
    {
        if ($acceptedFileTypes === []) {
            return [];
        }

        $normalized = MediaMime::normalizePatterns($acceptedFileTypes);

        return $normalized !== [] ? $normalized : ['image/*'];
    }

    public function close(): void
    {
        $this->isOpen = false;
        $this->reset(['uploadedFiles', 'search', 'typeFilter', 'detailMediaId']);
    }

    public function toggleSelection(int $mediaId): void
    {
        $this->authorizeMediaAbility('viewAny');

        $this->detailMediaId = $mediaId;

        if ($this->multiple) {
            if (in_array($mediaId, $this->selectedIds)) {
                $this->selectedIds = array_values(array_diff($this->selectedIds, [$mediaId]));
            } else {
                $this->selectedIds[] = $mediaId;
            }
        } else {
            $this->selectedIds = [$mediaId];
        }
    }

    public function isSelected(int $mediaId): bool
    {
        return in_array($mediaId, $this->selectedIds);
    }

    public function getDetailMediaProperty(): ?Media
    {
        if ($this->detailMediaId === null || ! $this->canBrowseMedia()) {
            return null;
        }

        return Media::query()->find($this->detailMediaId);
    }

    public function confirm(): void
    {
        $this->authorizeMediaAbility('viewAny');

        // Get full media data for selected IDs
        $selectedMedia = Media::whereIn('id', $this->selectedIds)->get()->toArray();

        $this->dispatch(
            'media-selected',
            statePath: $this->statePath,
            selectedIds: $this->selectedIds,
            selectedMedia: $selectedMedia
        );

        $this->close();
    }

    public function uploadFiles(): void
    {
        $this->authorizeMediaAbility('create');

        if (empty($this->uploadedFiles)) {
            return;
        }

        $uploadable = MediaMime::uploadableTypes($this->acceptedFileTypes);

        $this->validate([
            'uploadedFiles' => ['required', 'array'],
            'uploadedFiles.*' => ['required', 'file', 'max:' . UploadLimits::mediaMaxKb()],
        ]);

        if ($uploadable === []) {
            throw ValidationException::withMessages([
                'uploadedFiles' => __('mksine::media_picker.invalid_type'),
            ]);
        }

        foreach ($this->uploadedFiles as $index => $file) {
            $mime = $file->getMimeType() ?: $file->getClientMimeType();

            if (! MediaMime::matches($mime, $uploadable)) {
                throw ValidationException::withMessages([
                    "uploadedFiles.{$index}" => __('mksine::media_picker.invalid_type'),
                ]);
            }

            if (SvgSafety::isSvgUpload($mime, $file->getClientOriginalName()) && ! SvgSafety::fileIsSafe((string) $file->getRealPath())) {
                throw ValidationException::withMessages([
                    "uploadedFiles.{$index}" => __('mksine::media_picker.unsafe_svg'),
                ]);
            }
        }

        $disk = (string) config('mksine.media.disk', 'public');

        foreach ($this->uploadedFiles as $file) {
            $path = $file->store(MediaStoragePath::datedDirectory(), $disk);
            $url = Storage::disk($disk)->url($path);
            $mime = $file->getMimeType() ?: $file->getClientMimeType();

            $media = Media::create([
                'name' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                'file_name' => $file->getClientOriginalName(),
                'mime_type' => $mime,
                'path' => $path,
                'disk' => $disk,
                'size' => $file->getSize(),
                'width' => $this->getImageWidth($file),
                'height' => $this->getImageHeight($file),
                'url' => $url,
            ]);

            if ($this->multiple) {
                $this->selectedIds[] = $media->id;
            } else {
                $this->selectedIds = [$media->id];
            }

            $this->detailMediaId = $media->id;
        }

        $this->uploadedFiles = [];
    }

    protected function getImageWidth($file): ?int
    {
        if (str_starts_with($file->getMimeType(), 'image/')) {
            $imageInfo = getimagesize($file->getRealPath());

            return $imageInfo[0] ?? null;
        }

        return null;
    }

    protected function getImageHeight($file): ?int
    {
        if (str_starts_with($file->getMimeType(), 'image/')) {
            $imageInfo = getimagesize($file->getRealPath());

            return $imageInfo[1] ?? null;
        }

        return null;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingTypeFilter(): void
    {
        $this->resetPage();
    }

    protected function mediaQuery(): Builder
    {
        $query = Media::query()
            ->orderBy('created_at', 'desc');

        if ($this->search) {
            $query->where(function ($q) {
                $q->where('name', 'like', "%{$this->search}%")
                    ->orWhere('file_name', 'like', "%{$this->search}%");
            });
        }

        $this->constrainQueryToAcceptedTypes($query);

        if ($this->typeFilter) {
            $query->where('mime_type', 'like', "{$this->typeFilter}%");
        }

        return $query;
    }

    protected function constrainQueryToAcceptedTypes(Builder $query): void
    {
        $accepted = $this->acceptedFileTypes;

        if (
            $accepted === []
            || in_array('*', $accepted, true)
            || in_array('*/*', $accepted, true)
        ) {
            return;
        }

        $query->where(function (Builder $inner) use ($accepted): void {
            foreach ($accepted as $pattern) {
                if (str_ends_with($pattern, '/*')) {
                    $inner->orWhere('mime_type', 'like', substr($pattern, 0, -1) . '%');

                    continue;
                }

                $inner->orWhere('mime_type', $pattern);
            }
        });
    }

    public function getFileTypes(): array
    {
        $accepted = $this->acceptedFileTypes;
        $types = [
            '' => __('mksine::media_picker.all_types'),
        ];

        if (MediaMime::acceptsFamily($accepted, 'image/')) {
            $types['image/'] = __('mksine::media_picker.images');
        }

        if (MediaMime::acceptsFamily($accepted, 'video/')) {
            $types['video/'] = __('mksine::media_picker.videos');
        }

        if (MediaMime::acceptsFamily($accepted, 'audio/')) {
            $types['audio/'] = __('mksine::media_picker.audio');
        }

        if (MediaMime::acceptsFamily($accepted, 'application/')) {
            $types['application/pdf'] = __('mksine::media_picker.pdf');
            $types['application/'] = __('mksine::media_picker.documents');
        }

        return $types;
    }

    public function render(): View
    {
        $mediaItems = $this->isOpen && $this->canBrowseMedia()
            ? $this->mediaQuery()->paginate(24)
            : $this->emptyMediaPaginator();

        return view('mksine::livewire.media-picker-modal', [
            'mediaItems' => $mediaItems,
            'fileTypes' => $this->getFileTypes(),
        ]);
    }

    protected function emptyMediaPaginator(): LengthAwarePaginator
    {
        return new LengthAwarePaginator([], 0, 24);
    }
}
