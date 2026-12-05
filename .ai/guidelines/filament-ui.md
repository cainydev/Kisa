# Filament UI

- Build dashboards, lists, and detail screens with native Filament 5 primitives (`StatsOverviewWidget`, `TableWidget`, `ChartWidget`, `Table`, `Schema` / `Infolist`, `RelationManager`, `getHeaderActions()`, modal `Action`s) before reaching for a custom Blade view.
- When a custom page or widget view is genuinely needed, compose it from Filament's Blade components (`<x-filament::section>`, `<x-filament::tabs>`, `<x-filament::badge>`, `<x-filament::button>`, `<x-filament::input.wrapper>`, `<x-filament::input>`, `<x-filament::input.select>`) instead of hand-rolled HTML cards, tabs, pills, or raw `<input>` / `<select>` elements.
- Always assign `$navigationGroup` using `App\Enums\NavigationGroup` cases, never raw strings — mixing enums and strings creates duplicate sidebar groups.
- Never show the same records in both a Resource Edit form repeater and a RelationManager below it. If drafts are edited inline in a repeater, scope the RelationManager strictly to non-draft records and hide it via `canViewForRecord()` when none exist.
- Eager-load relationships used by table columns and keep table rows compact (single-line truncated summaries with tooltips rather than tall multi-line wraps).
- Check Filament v5 docs via Laravel Boost `search-docs` before writing custom workarounds, and run `bun run build` after changing Blade or CSS files.
