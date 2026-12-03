<?php

namespace App\Http\Controllers;

use App\Office\Updates\UpdateEntry;
use App\Office\Updates\UpdateLog;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** "What's new": every change made to the office, newest first. Open to everyone signed in. */
class UpdateController extends Controller
{
    /** How many entries show before "Show older updates". */
    public const PER_PAGE = 30;

    public function index(Request $request, UpdateLog $log): View
    {
        $all = $log->all();

        $area = (string) $request->query('area', '');
        if (! array_key_exists($area, UpdateLog::AREAS)) {
            $area = '';
        }
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);

        $found = array_values(array_filter(
            $all,
            static fn (UpdateEntry $entry): bool => ($area === '' || $entry->area === $area) && $entry->matches($search),
        ));

        $showAll = $request->boolean('older');
        $shown = $showAll ? $found : array_slice($found, 0, self::PER_PAGE);

        // Only the areas that have news get a filter chip.
        $used = array_unique(array_map(static fn (UpdateEntry $entry): string => $entry->area, $all));
        $areas = array_filter(UpdateLog::AREAS, static fn (string $key): bool => in_array($key, $used, true), ARRAY_FILTER_USE_KEY);

        return view('updates.index', [
            'days' => collect($shown)->groupBy(static fn (UpdateEntry $entry): string => $entry->date->format('Y-m-d')),
            'areas' => $areas,
            'area' => $area,
            'search' => $search,
            'hidden' => count($found) - count($shown),
            'latest' => $log->latestKey(),
        ]);
    }

    public function show(string $key, UpdateLog $log): View
    {
        $entry = $log->find($key);
        abort_if($entry === null, 404);

        return view('updates.show', ['entry' => $entry, 'latest' => $log->latestKey()]);
    }

    /** An entry's picture. Only a file the entry names; never served from public/. */
    public function image(string $key, string $file, UpdateLog $log): BinaryFileResponse
    {
        $path = $log->imagePath($key, $file);
        abort_if($path === null, 404);

        return response()->file($path, ['Cache-Control' => 'private, max-age=86400']);
    }
}
