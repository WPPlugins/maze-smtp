<?php
/**
 * The colour tokens of the test email, taken from the MazeSMTP logo.
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Templates;

defined('ABSPATH') || exit;

/**
 * Hex values for inline styles. Body text pairs meet 4.5:1 on the surface they sit on. `TEAL` is never used for body
 * text (4.05:1 on white); it colours the wordmark and the step circles only.
 *
 * @since 1.2.0
 */
final class EmailPalette
{
    /** Headings, the wordmark's "Maze", values. */
    public const INK = '#19364D';

    /** Intro line, sign-off, the button fill. */
    public const BODY = '#244E60';

    /** Labels, sub-labels, the footnote and the footer. */
    public const MUTED = '#607586';

    /** "SMTP" in the wordmark and the step circles. */
    public const TEAL = '#238C8A';

    /** The line between the steps. Decorative. */
    public const ROUTE = '#4FA9A0';

    /** The page background and the details tile. */
    public const CANVAS = '#F8FCFC';

    /** Card and tile borders. */
    public const LINE = '#D8E8E9';

    public const WHITE = '#FFFFFF';

    /**
     * Inter where it is installed; most recipients see the system sans-serif fallbacks. The family names are unquoted,
     * so the value needs no HTML encoding inside a style attribute.
     */
    public const FONT = 'Inter, Segoe UI, Arial, Helvetica, sans-serif';

    private function __construct()
    {
    }
}
