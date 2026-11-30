<?php

declare(strict_types=1);

namespace App\Livewire\Founder;

use Illuminate\Support\Str;
use Illuminate\View\View;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Founder → Run Book: renders resources/docs/runbook.md read-only. The file
 * lives under resources/ rather than docs/ because .vaporignore excludes
 * /docs from deploys. Headings get GitHub-style ids so the file's own
 * contents links work on the page.
 */
#[Layout('components.layouts.app')]
class Runbook extends Component
{
    public const string PATH = 'docs/runbook.md';

    public function html(): string
    {
        $path = resource_path(self::PATH);

        abort_unless(is_file($path), 404);

        $html = Str::markdown(
            (string) file_get_contents($path),
            [
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                'heading_permalink' => [
                    'apply_id_to_heading' => true,
                    'insert' => 'none',
                    'id_prefix' => '',
                    'fragment_prefix' => '',
                ],
            ],
            [new HeadingPermalinkExtension],
        );

        // Wide tables scroll inside their own box instead of the page on phones.
        return str_replace(
            ['<table>', '</table>'],
            ['<div class="overflow-x-auto"><table>', '</table></div>'],
            $html,
        );
    }

    public function render(): View
    {
        return view('livewire.founder.runbook', [
            'html' => $this->html(),
        ]);
    }
}
