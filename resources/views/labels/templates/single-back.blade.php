@php
    use App\Labels\BioMode;

    $headingColor = $headingColor ?? '#d8dc8e';
    $subtitleColor = $subtitleColor ?? '#6f7070';
    $textColor = $textColor ?? '#1c1d1c';
    $brand = config('labels.brand');
    $latin = trim((string) ($latinName ?? ''));
    $displayName = $displayName ?? $backTitle;
    $cutForm = trim((string) ($cutForm ?? ''));

    // Bio resolution. For a single-material product the recipe is the material itself, so
    // `from_stock` looks at the material's bags; `bio` and `none` are explicit
    // overrides. The material is implicitly the only one in `entity->materials`.
    $bioMode = BioMode::tryFrom((string) ($bioMode ?? '')) ?? BioMode::Bio;
    $isBio = (function () use ($bioMode, $entity) {
        if ($bioMode === BioMode::Bio) {
            return true;
        }
        if ($bioMode === BioMode::None || ! $entity) {
            return false;
        }
        // from_stock — walk the (single) material's bags
        foreach ($entity?->recipeMaterials() ?? [] as $material) {
            if ($bioMode->materialIsBio($material)) {
                return true;
            }
        }

        return false;
    })();
    // Single-ingredient labels can show seals if the material qualifies as bio.
    $bioSealsAllowed = $isBio;

    // Build the brewing-instructions paragraph from the resolved display name
    // and brewing values when no override is set. The display-name fallback
    // means setting `displayName = "Angelikawurzel"` on a label flows through
    // here automatically.
    //
    // Tokens supported in any preparationBody value (including overrides):
    //   {prepAmount}    → e.g. "1-2"
    //   {prepTime}      → e.g. "5-8 Min."
    //   {prepTimeLong}  → "5-8 Min." → "5-8 Minuten"
    //   {displayName}   → e.g. "Brennnesselblätter"
    $expandPrepTime = function (?string $t): string {
        $t = trim((string) $t);
        if ($t === '') {
            return '';
        }
        // "5 Min." / "5 Min" / "5 min." → "5 Minuten" (drop the period, expand the abbreviation).
        return preg_replace('/\bMin\b\.?/iu', 'Minuten', $t);
    };
    $prepAmountVal = trim((string) ($prepAmount ?? ''));
    $prepAmountForBody = preg_replace('/\s*TL\s*$/iu', '', $prepAmountVal);
    $prepTimeLong = $expandPrepTime($prepTime ?? '');
    $tokens = [
        '{prepAmount}' => $prepAmountForBody !== '' ? $prepAmountForBody : '1-2',
        '{prepTime}' => $prepTime ?? '5-8 Min.',
        '{prepTimeLong}' => $prepTimeLong !== '' ? $prepTimeLong : '5-8 Minuten',
        '{displayName}' => $displayName,
    ];

    $hyphenator = app(\App\Labels\Hyphenator::class);
    // Strip stored soft hyphens so {token} placeholders match, run substitution,
    // then re-hyphenate the final text so the output is line-break-friendly.
    $stripSoftHyphens = fn (?string $s) => str_replace("\u{00AD}", '', (string) $s);
    $preparationBodyText = (! empty($preparationBody))
        ? $hyphenator->hyphenate(strtr($stripSoftHyphens($preparationBody), $tokens))
        : $hyphenator->hyphenate(
            strtr('{prepAmount} Teelöffel {displayName} mit ca. 250 ml siedendem Wasser übergießen und nach {prepTimeLong} abseihen.', $tokens)
        );

    // Captions under the prep icons. Operators may type "\n" in the field to
    // force a line break — convert it to <br> while escaping the rest.
    $renderCaption = function (?string $value): string {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $escaped = e($value);
        return str_replace(['\\n', "\n"], '<br>', $escaped);
    };

    $imgSrc = function ($media) {
        if (!$media || !is_file($media->getPath())) {
            return null;
        }
        $mime = $media->mime_type ?: mime_content_type($media->getPath());
        return 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($media->getPath()));
    };

    $fontFace = function ($media, string $family): ?string {
        if (!$media || !is_file($media->getPath())) {
            return null;
        }
        $ext = strtolower(pathinfo($media->getPath(), PATHINFO_EXTENSION));
        $format = match ($ext) {
            'otf' => 'opentype',
            'ttf' => 'truetype',
            'woff' => 'woff',
            'woff2' => 'woff2',
            default => 'opentype',
        };
        $mime = $media->mime_type ?: 'font/' . $ext;
        $data = base64_encode(file_get_contents($media->getPath()));
        return "@font-face { font-family: '{$family}'; font-display: block; src: url(data:{$mime};base64,{$data}) format('{$format}'); }";
    };

    $bioSealSrc = $bioSealsAllowed ? $imgSrc($bioSeal ?? null) : null;
    $gruenPunktSrc = $imgSrc($gruenPunkt ?? null);
    $euBioLeafSrc = $bioSealsAllowed ? $imgSrc($euBioLeaf ?? null) : null;
    $prepAmountIconSrc = $imgSrc($prepAmountIcon ?? null);
    $prepTemperatureIconSrc = $imgSrc($prepTemperatureIcon ?? null);
    $prepTimeIconSrc = $imgSrc($prepTimeIcon ?? null);

    $titleFontFace = $fontFace($titleFont ?? null, 'label-title');
    $bodyFontFace = $fontFace($bodyFont ?? null, 'label-body');
    $italicFontFace = $fontFace($italicFont ?? null, 'label-italic');
    $subtitleFontFace = $fontFace($subtitleFont ?? null, 'label-subtitle');
    $accentFontFace = $fontFace($accentFont ?? null, 'label-accent');

    // Body text size override (mm). Drives a single CSS variable used by
    // every block-level text rule on the back (ingredients, preparation-body,
    // usage-note, safety-hint). Leave blank to use the template default.
    $bodyFontSizeMm = (float) ($bodyFontSize ?? 0);
    $bodyFontSizeCss = $bodyFontSizeMm > 0 ? sprintf('%.2fmm', $bodyFontSizeMm) : '3.5mm';
@endphp
<x-label-page :width="$width" :height="$height" :bleed="$bleed" :marks="$marks" :slug="$slug ?? null">
    <style>
        {!! $titleFontFace !!}
        {!! $bodyFontFace !!}
        {!! $italicFontFace !!}
        {!! $subtitleFontFace !!}
        {!! $accentFontFace !!}
        .label-back {
            --lp-body-size: {{ $bodyFontSizeCss }};
            position: relative;
            width: 100%;
            height: 100%;
            box-sizing: border-box;
            padding: 5mm 5mm;
            color: {{ $textColor }};
            font-family: 'label-body', -apple-system, sans-serif;
            font-size: var(--lp-body-size);
            line-height: 1;
            display: flex;
            flex-direction: column;
        }
        /* The title sits at the top with a fixed gap below; everything from
           Inhaltsstoffe down lives inside .back-flow, which takes the rest
           of the height and distributes its children with space-between. */
        .label-back .back-flow {
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 1mm;
        }
        /* Keep every section block at its natural size — never shrink to fit
           the column. Overflow then becomes visible (sections overlap the
           sticker zone or each other) so we can spot layout problems instead
           of having flex silently squish things. */
        .label-back > *,
        .label-back .back-flow > * {
            flex-shrink: 0;
        }
        .label-back .title {
            font-family: 'label-title', 'label-body', -apple-system, sans-serif;
            font-size: 6mm;
            line-height: 1;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            color: {{ $headingColor }};
            margin: 0 0 0.75mm 0;
        }
        .label-back .ingredients {
            margin: 0;
            line-height: 1.1;
            hyphens: auto;
            -webkit-hyphens: auto;
            hyphenate-limit-chars: 6 3 3;
        }
        .label-back .latin { font-family: 'label-italic', 'label-body', -apple-system, sans-serif; font-style: italic; }
        /* Shared heading style: "Inhaltsstoffe:", "Zubereitungshinweise:",
           "Sicherheitshinweis:" — same typography regardless of position. */
        .label-back .section-heading {
            font-family: 'label-title', 'label-body', -apple-system, sans-serif;
            font-size: var(--lp-body-size);
            line-height: 1;
        }
        .label-back h3.section-heading {
            margin: 0;
        }
        /* Three columns laid out left / center / right with a shared two-row
           subgrid so icons in row 1 stay aligned across items and captions in
           row 2 do too — even when one caption wraps to a second line. Within
           each item, both icon and caption are independently centered. */
        .label-back .prep-row {
            display: grid;
            grid-template-columns: auto auto auto;
            grid-template-rows: auto auto;
            justify-content: space-between;
            margin: 0;
        }
        .label-back .prep-row .item {
            display: grid;
            grid-template-rows: subgrid;
            grid-row: span 2;
            justify-items: center;
        }
        .label-back .prep-row .item:nth-child(1) { justify-self: start; }
        .label-back .prep-row .item:nth-child(2) { justify-self: center; }
        .label-back .prep-row .item:nth-child(3) { justify-self: end; }
        .label-back .prep-row .icon {
            display: flex;
            align-items: end;
            justify-content: center;
            height: 25mm;
            margin-bottom: 2.5mm;
        }
        .label-back .prep-row .icon img,
        .label-back .prep-row .icon svg {
            width: auto;
            height: 25mm;
            object-fit: contain;
            display: block;
        }
        .label-back .prep-row .caption {
            align-self: start;
            font-family: 'label-accent', 'label-body', -apple-system, sans-serif;
            font-size: 3.88mm;
            line-height: 1;
            text-align: center;
            color: {{ $textColor }};
        }
        .label-back .preparation-body {
            margin: 0;
            line-height: 1.1;
            text-align: justify;
            hyphens: auto;
            -webkit-hyphens: auto;
            hyphenate-limit-chars: 6 3 3;
        }
        .label-back .usage-note {
            margin: 0;
            line-height: 1.1;
        }
        .label-back .safety-hint {
            margin: 0;
            line-height: 1.1;
            text-align: justify;
            hyphens: auto;
            -webkit-hyphens: auto;
            hyphenate-limit-chars: 6 3 3;
        }
        /* Seals row: full-width strip with the fill-hint on the left and the
           seals group on the right (justify-between). */
        .label-back .seals-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin: 0;
        }
        .label-back .seals-row .fill-hint {
            font-size: 2.82mm;
            line-height: 1.2;
            max-width: 36mm;
        }
        /* Seal group: flex row, items aligned to the start (top) so the
           EU-seal column can hang the caption below without affecting the
           other seals' vertical placement. */
        .label-back .seals-row .seals {
            display: flex;
            justify-content: flex-end;
            align-items: flex-start;
            gap: 2mm;
        }
        .label-back .seals-row .seals .gruen-punkt,
        .label-back .seals-row .seals .bio-seal {
            height: 13mm;
            width: auto;
            object-fit: contain;
            display: block;
        }
        /* Bottom flex child holding the placement bar plus the sticker overlay
           that physically covers it. The sticker is sized to its real-world
           extent so this child's height is the sticker's height — that
           reserves exactly the right amount of space at the bottom of the
           page when justify-content distributes the rest. */
        .label-back .footer {
            position: relative;
            width: 95mm;
            height: 48mm;
            margin: 0 auto;
            pointer-events: none;
        }
        .label-back .footer .bar {
            position: absolute;
            left: 50%;
            bottom: 0;
            transform: translateX(-50%);
            width: 50.20mm;
            height: 0.50mm;
            background: #d8d8d8;
            border-radius: 0.25mm;
        }
        .label-back .footer .outline {
            position: absolute;
            inset: 0;
            background: rgba(255, 0, 128, 0.12);
            border: 0.3mm dashed #ff0080;
            z-index: 99;
        }
        .label-back .footer .footer-label {
            position: absolute;
            top: 1mm;
            left: 1mm;
            font-size: 2.5mm;
            color: #ff0080;
            font-family: -apple-system, sans-serif;
        }
    </style>
    <div class="label-back">
        <h1 class="title">{{ $backTitle }}</h1>

        <div class="back-flow">
        <p class="ingredients">
            <span class="section-heading">Inhaltsstoffe:</span>
            @if ($isBio)Bio @endif{{ $displayName }}@if ($cutForm !== '') {{ $cutForm }}@endif@if ($latin) (<span class="latin">{{ $latin }}</span>)@endif@if ($isBio) aus kontrolliert biologischem Anbau aus {{ $brand['oeko_origin'] ?? 'EU-/Nicht-EU-Landwirtschaft' }} {{ $brand['oeko_code'] ?? 'DE-ÖKO-039' }}@endif
        </p>

        @if (! empty($usageNote))
            <p class="usage-note"><span class="section-heading">Anwendung:</span> {{ $usageNote }}</p>
        @endif

        @php $iconsVisible = ! isset($showPrepIcons) || $showPrepIcons; @endphp
        @if ($iconsVisible)
            <div class="prep-section">
                <h3 class="section-heading">{{ $preparationTitle ?? 'Zubereitungshinweise:' }}</h3>
                <div class="prep-row">
                    <div class="item">
                        <div class="icon">@if ($prepAmountIconSrc)<img src="{{ $prepAmountIconSrc }}" alt="">@endif</div>
                        <div class="caption">{!! $renderCaption($prepAmount) !!}</div>
                    </div>
                    <div class="item">
                        <div class="icon">@if ($prepTemperatureIconSrc)<img src="{{ $prepTemperatureIconSrc }}" alt="">@endif</div>
                        <div class="caption">{!! $renderCaption($prepTemperature) !!}</div>
                    </div>
                    <div class="item">
                        <div class="icon">@if ($prepTimeIconSrc)<img src="{{ $prepTimeIconSrc }}" alt="">@endif</div>
                        <div class="caption">{!! $renderCaption($prepTime) !!}</div>
                    </div>
                </div>
            </div>

            <p class="preparation-body">{{ $preparationBodyText }}</p>
        @else
            <p class="preparation-body"><span class="section-heading">{{ $preparationTitle ?? 'Zubereitungshinweise:' }}</span> {{ $preparationBodyText }}</p>
        @endif

        @if (! empty($preparation2Body))
            <p class="preparation-body">@if (! empty($preparation2Title))<span class="section-heading">{{ $preparation2Title }}</span> @endif{{ $preparation2Body }}</p>
        @endif

        <p class="safety-hint"><span class="section-heading">Sicherheitshinweis:</span> {{ $safetyHint }}</p>

        <div class="seals-row">
            <div class="fill-hint">{{ $fillVolumeHint }}</div>
            <div class="seals">
                @if ($gruenPunktSrc) <img src="{{ $gruenPunktSrc }}" class="gruen-punkt" alt=""> @endif
                @if ($bioSealSrc) <img src="{{ $bioSealSrc }}" class="bio-seal" alt=""> @endif
                <x-eu-bio-seal
                    :src="$euBioLeafSrc"
                    :code="$brand['oeko_code'] ?? 'DE-ÖKO-039'"
                    :origin="$brand['oeko_origin'] ?? 'EU-/Nicht-EU-Landwirtschaft'"
                    captionLayout="stacked"
                    :color="$textColor"
                />
            </div>
        </div>

        <div class="footer">
            <div class="bar"></div>
            @if (! empty($showStickerOutline))
                <div class="outline">
                    <span class="footer-label">Aufkleber 95×48 mm</span>
                </div>
            @endif
        </div>
        </div>{{-- /.back-flow --}}
    </div>
</x-label-page>
