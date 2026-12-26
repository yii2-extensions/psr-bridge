<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\runtime;

/**
 * Provides the logo of the server, for a debugger that shows it next to the name.
 *
 * A runtime with a logo implements it besides {@see RuntimeInterface}. Without it the reader shows an icon of its own.
 */
interface RuntimeLogoInterface
{
    /**
     * Returns the logo as an SVG document encoded in UTF-8.
     *
     * It is shown at about 20 pixels, on light and on dark backgrounds, and a debugger stores it with every captured
     * request: return a small square mark that needs no script, font, or other external resource.
     */
    public function getLogo(): string;
}
