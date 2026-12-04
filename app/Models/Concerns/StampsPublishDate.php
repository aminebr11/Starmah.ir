<?php

namespace App\Models\Concerns;

use App\Support\Jalali;
use Carbon\Carbon;

/**
 * «تاریخِ انتشار» روی کارتِ بازی و آزمون.
 *
 * لحظه‌ی انتشار در همان ستونِ JSONِ مدل («rules» / «meta» / «config») با کلیدِ «published_at» نگه
 * داشته می‌شود — بدونِ ستونِ تازه و بدونِ مایگریشن. با رویدادِ «saving» ثبت می‌شود، پس از هر راهی
 * که یک مورد منتشر شود (فرمِ معلم، دکمه‌ی «انتشار»، بات…) درست می‌ماند.
 *  - هر بار که مورد از «منتشرنشده» به «منتشرشده» برود، تاریخِ تازه ثبت می‌شود.
 *  - ذخیره‌ی دوباره‌ی یک موردِ منتشرشده تاریخ را عوض نمی‌کند (حتی اگر فرم JSON را بازنویسی کند).
 *  - موردهای قدیمی که تاریخ ندارند، تاریخِ ساختشان را نشان می‌دهند.
 *
 * هر مدل تعریف می‌کند: publishStampColumn()، isPublishedState($original) و (اختیاری) scheduledPublishAt().
 */
trait StampsPublishDate
{
    /** نامِ ستونِ JSON که تاریخ در آن می‌ماند. */
    abstract protected function publishStampColumn(): string;

    /** آیا مورد منتشرشده است؟ با $original=true حالتِ پیش از این ذخیره را می‌سنجد. */
    abstract public function isPublishedState(bool $original = false): bool;

    /** اگر انتشار برای زمانی دیگر زمان‌بندی شده، همان زمان (وگرنه null). */
    protected function scheduledPublishAt(): ?Carbon
    {
        return null;
    }

    public static function bootStampsPublishDate(): void
    {
        static::saving(function ($model) {
            $col = $model->publishStampColumn();
            $data = $model->getAttribute($col);
            $data = is_array($data) ? $data : [];
            $old = $model->exists ? $model->getOriginal($col) : null;
            $old = is_array($old) ? $old : [];

            if ($model->isPublishedState(false) && ! ($model->exists && $model->isPublishedState(true))) {
                $data['published_at'] = now()->toIso8601String();           // تازه منتشر شد
            } elseif (empty($data['published_at']) && ! empty($old['published_at'])) {
                $data['published_at'] = $old['published_at'];               // فرمِ ویرایش JSON را بازنویسی کرد؛ تاریخ نپرد
            }
            if ($data !== []) {
                $model->setAttribute($col, $data);
            }
        });
    }

    /** تاریخِ انتشار: زمانِ زمان‌بندی‌شده، یا لحظه‌ی انتشار، یا (برای موردهای قدیمی) تاریخِ ساخت. */
    public function publishedOn(): ?Carbon
    {
        if ($s = $this->scheduledPublishAt()) {
            return $s;
        }
        $stamp = ($this->getAttribute($this->publishStampColumn()) ?? [])['published_at'] ?? null;

        return $stamp ? Carbon::parse($stamp) : $this->created_at;
    }

    /** برای کارت: «۲۴ آبان ۱۴۰۵». */
    public function publishedOnJalali(): ?string
    {
        $d = $this->publishedOn();

        return $d ? Jalali::format($d) : null;
    }
}
