<?php

declare(strict_types=1);

namespace App\Livewire\Sfdi\Concerns;

use Flux\Flux;

/**
 * Student Preview (WebRegistration::previewAsStudent()) shows an Event
 * Manager a real student's StudentFolder pages. It's a look, not a way to
 * change that student's record: every save on these pages refuses while
 * the session is a preview. Actions stay visible (so the page looks like
 * the student's); pressing one explains instead of saving.
 */
trait RespectsEventManagerPreview
{
    protected function isEventManagerPreviewSession(): bool
    {
        return session('impersonation_scope') === 'event_manager_student_preview';
    }

    /**
     * True (after telling the user why) when this is a preview, so the
     * caller returns without saving.
     */
    protected function refuseDuringPreview(): bool
    {
        if (! $this->isEventManagerPreviewSession()) {
            return false;
        }

        Flux::toast(
            text: "You're previewing this student's pages, so nothing here is saved.",
            heading: 'Preview only',
            variant: 'warning',
        );

        return true;
    }
}
