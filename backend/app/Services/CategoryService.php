<?php

namespace App\Services;

use App\DTOs\CategoryData;
use App\Models\Category;
use App\Repositories\Contracts\CategoryRepositoryInterface;
use App\Services\Qr\QrCodeManager;
use App\Support\Slug;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CategoryService
{
    public function __construct(private CategoryRepositoryInterface $categories, private ImageUploadService $images, private QrCodeManager $qr) {}

    public function create(CategoryData $dto): Category
    {
        return DB::transaction(function () use ($dto) {
            $cat = $this->categories->create($this->payload($dto) + ['path' => '', 'depth' => 0]);
            $this->place($cat, $dto->parentId);
            DB::afterCommit(fn () => $this->qr->syncCategory($cat->refresh()));

            return $cat->refresh();
        });
    }

    public function update(Category $category, CategoryData $dto): Category
    {
        return DB::transaction(function () use ($category, $dto) {
            $oldPath = $category->path;
            $cat = $this->categories->update($category, $this->payload($dto, $category));
            if ($cat->parent_id !== $dto->parentId || $cat->path === '') {
                $this->place($cat, $dto->parentId);
                $this->rebaseDescendants($cat, $oldPath);
            }
            DB::afterCommit(fn () => $this->qr->syncCategory($cat->refresh()));

            return $cat->refresh();
        });
    }

    public function delete(Category $category): void
    {
        if ($this->categories->hasChildren($category)) {
            throw ValidationException::withMessages(['category' => __('admin.category_has_children')]);
        }
        $this->images->deletePath($category->image);
        $this->categories->update($category, ['image' => null]);
        $this->categories->delete($category);
        $this->qr->deleteForCategory($category);
    }

    /**
     * Store a new image for the category WITHOUT deleting the previous file (marketing suggestions keep it for rollback). Returns the old path.
     */
    public function replaceImage(Category $category, UploadedFile $file): ?string
    {
        $old = $category->image;
        $this->categories->update($category, ['image' => $this->images->store($file, 'categories')['path']]);

        return $old;
    }

    /** Rollback of replaceImage(): put $previous back; the $added file is deleted only while it is still the current image. */
    public function restoreImage(Category $category, ?string $previous, ?string $added): void
    {
        if ($category->image !== $added) {
            return;   // changed again since: leave the newer image alone
        }
        $this->categories->update($category, ['image' => $previous]);
        if ($added && $added !== $previous) {
            $this->images->deletePath($added);
        }
    }

    /** Sets parent_id/path/depth from the parent. */
    private function place(Category $cat, ?int $parentId): void
    {
        $parent = $parentId ? $this->categories->findOrFail($parentId) : null;
        $cat->forceFill([
            'parent_id' => $parent?->id,
            'path' => ($parent ? $parent->path.'/' : '').$cat->id,
            'depth' => $parent ? $parent->depth + 1 : 0,
        ])->save();
    }

    private function rebaseDescendants(Category $cat, string $oldPath): void
    {
        if ($oldPath === '' || $oldPath === $cat->path) {
            return;
        }
        $delta = $cat->depth - (substr_count($oldPath, '/'));
        $this->categories->query()->where('path', 'like', $oldPath.'/%')->get()->each(function (Category $d) use ($oldPath, $cat, $delta) {
            $d->forceFill(['path' => $cat->path.substr($d->path, strlen($oldPath)), 'depth' => $d->depth + $delta])->save();
        });
    }

    private function payload(CategoryData $dto, ?Category $cat = null): array
    {
        $data = [
            'name' => $dto->name,
            'description' => $dto->description,
            'slug' => Slug::unique(Category::class, $dto->slug ?: $cat?->slug, $dto->name, $cat?->id),
            'icon' => $dto->icon,
            'sort_order' => $dto->sortOrder,
            'is_draft' => $dto->isDraft ?? (bool) $cat?->is_draft,
            'is_active' => $dto->isActive,
        ];
        if ($dto->image) {
            $data['image'] = $this->images->storeSingle($dto->image, 'categories', $cat?->image);
        } elseif ($dto->removeImage && $cat?->image) {
            $this->images->deletePath($cat->image);
            $data['image'] = null;
        }

        return $data;
    }
}
