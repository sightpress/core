<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Code;

use SightPress\Module\Block\CodeLanguage;

/**
 * The languages core offers in the `code` block. Two have no highlighter: plain text, and a shell session (commands
 * after a prompt, with what they print), whose copy button copies only the commands.
 */
final class CodeLanguages
{
    public const string PLAIN = 'plaintext';

    public const string SHELL_SESSION = 'shell-session';

    /** id => [name, aliases] */
    private const array HIGHLIGHTED = [
        'apache' => ['Apache', []],
        'bash' => ['Bash', ['sh', 'shell']],
        'blade' => ['Blade', []],
        'c' => ['C', []],
        'cpp' => ['C++', ['c++']],
        'csharp' => ['C#', ['c#', 'cs']],
        'css' => ['CSS', []],
        'diff' => ['Diff', ['patch']],
        'dockerfile' => ['Dockerfile', ['docker']],
        'dotenv' => ['.env', ['env']],
        'go' => ['Go', ['golang']],
        'graphql' => ['GraphQL', ['gql']],
        'html' => ['HTML', []],
        'http' => ['HTTP', []],
        'ini' => ['INI', []],
        'java' => ['Java', []],
        'javascript' => ['JavaScript', ['js']],
        'json' => ['JSON', []],
        'jsx' => ['JSX', []],
        'kotlin' => ['Kotlin', ['kt']],
        'markdown' => ['Markdown', ['md']],
        'nginx' => ['nginx', []],
        'php' => ['PHP', []],
        'python' => ['Python', ['py']],
        'ruby' => ['Ruby', ['rb']],
        'rust' => ['Rust', ['rs']],
        'scss' => ['SCSS', ['sass']],
        'sql' => ['SQL', []],
        'svelte' => ['Svelte', []],
        'swift' => ['Swift', []],
        'terraform' => ['Terraform', ['hcl']],
        'toml' => ['TOML', []],
        'tsx' => ['TSX', []],
        'twig' => ['Twig', []],
        'typescript' => ['TypeScript', ['ts']],
        'vue' => ['Vue', []],
        'xml' => ['XML', []],
        'yaml' => ['YAML', ['yml']],
    ];

    /**
     * @return list<CodeLanguage>
     */
    public static function all(): array
    {
        $languages = [
            new CodeLanguage(self::PLAIN, 'Plain text', ['text', 'txt']),
            new CodeLanguage(self::SHELL_SESSION, 'Shell session', ['console']),
        ];
        foreach (self::HIGHLIGHTED as $id => [$label, $aliases]) {
            $languages[] = new CodeLanguage($id, $label, $aliases, TempestHighlighter::class);
        }

        return $languages;
    }
}
