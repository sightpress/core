<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

/**
 * Writes the generated reference as HTML tables inside Markdown, so every table has a caption, a header row and
 * row headers (Markdown tables can't have captions). No cell is ever empty: an empty value becomes the column's
 * placeholder, such as "None".
 */
final class Html
{
    /**
     * Escapes text and turns `code` spans into <code> elements.
     */
    public static function text(string $text): string
    {
        $parts = preg_split('/(`[^`]+`)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $html = '';
        foreach ($parts === false ? [$text] : $parts as $part) {
            $html .= str_starts_with($part, '`') && str_ends_with($part, '`') && strlen($part) > 2
                ? self::code(substr($part, 1, -1))
                : htmlspecialchars($part, ENT_QUOTES | ENT_HTML5);
        }

        return $html;
    }

    public static function code(string $code): string
    {
        return '<code>' . htmlspecialchars($code, ENT_QUOTES | ENT_HTML5) . '</code>';
    }

    /**
     * A list of HTML items: one item as it is, several as a bulleted list.
     *
     * @param list<string> $items HTML
     */
    public static function items(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        return self::list($items);
    }

    /**
     * A bulleted list of HTML items, even of one.
     *
     * @param list<string> $items HTML
     */
    public static function list(array $items): string
    {
        return '<ul>' . implode('', array_map(static fn (string $item): string => '<li>' . $item . '</li>', $items)) . '</ul>';
    }

    /**
     * @param list<string>       $headers      plain text
     * @param list<list<string>> $rows         HTML cells; the first cell of each row is its header
     * @param list<string>       $placeholders plain text shown in an empty cell of each column
     */
    public static function table(string $caption, array $headers, array $rows, array $placeholders = []): string
    {
        $html = "<table>\n<caption>" . self::text($caption) . "</caption>\n<thead>\n<tr>";
        foreach ($headers as $header) {
            $html .= '<th scope="col">' . self::text($header) . '</th>';
        }
        $html .= "</tr>\n</thead>\n<tbody>\n";
        foreach ($rows as $row) {
            if (count($row) !== count($headers)) {
                throw new ReferenceException(sprintf('A row of the table "%s" has %d cells, not %d.', $caption, count($row), count($headers)));
            }
            $html .= '<tr>';
            foreach ($row as $column => $cell) {
                if (trim($cell) === '') {
                    $cell = self::text($placeholders[$column] ?? throw new ReferenceException(sprintf('The table "%s" has an empty cell in the column "%s".', $caption, $headers[$column])));
                }
                $html .= $column === 0 ? '<th scope="row">' . $cell . '</th>' : '<td>' . $cell . '</td>';
            }
            $html .= "</tr>\n";
        }

        return $html . "</tbody>\n</table>\n";
    }
}
