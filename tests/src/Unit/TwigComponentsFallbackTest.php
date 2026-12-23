<?php

namespace Drupal\Tests\vactory_dashboard\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Checks that the templates of the module never need a theme namespace.
 *
 * The "twigComponents" Twig namespace is declared by a theme of the project
 * (vactory_admin, vactory), not by the module. A template of the module that
 * includes, embeds or extends "@twigComponents/…" alone answers 500 when
 * that namespace is missing (test stack, site without the theme). It passes
 * a list instead, whose last template is shipped by the module: Twig takes
 * the first template it finds (Redmine #73214). Same rule as the
 * TwigComponentsFallbackTest of the vactory_starter_kit profile.
 *
 * @group vactory_dashboard
 */
class TwigComponentsFallbackTest extends UnitTestCase {

  /**
   * Every @twigComponents template of the module has a fallback.
   */
  public function testTwigComponentsHaveFallback(): void {
    $module = dirname(__DIR__, 3);
    $found = [];
    foreach (self::templateFiles($module) as $file) {
      $path = substr($file->getPathname(), strlen($module) + 1);
      foreach (self::linesWithoutFallback(file_get_contents($file->getPathname())) as $line) {
        $found[] = "$path:$line";
      }
    }
    sort($found);
    $this->assertSame([], $found, 'Pass a list to Twig, ending with a template of the module: ["@twigComponents/icons/users.html.twig", "@vactory_dashboard/icons/users.html.twig"].');
  }

  /**
   * Every fallback named after a @twigComponents template is in the module.
   */
  public function testFallbacksExist(): void {
    $module = dirname(__DIR__, 3);
    $missing = [];
    $checked = 0;
    foreach (self::templateFiles($module) as $file) {
      preg_match_all('/"@twigComponents\/[^"]+",\s*"@(\w+)\/([^"]+)"/', file_get_contents($file->getPathname()), $fallbacks, PREG_SET_ORDER);
      foreach ($fallbacks as [, $namespace, $template]) {
        $checked++;
        if ($namespace !== 'vactory_dashboard' || !is_file($module . '/templates/' . $template)) {
          $missing[] = substr($file->getPathname(), strlen($module) + 1) . ": @$namespace/$template";
        }
      }
    }
    $this->assertGreaterThan(0, $checked);
    $this->assertSame([], $missing, 'Fallback templates not found in the module.');
  }

  /**
   * The checker accepts a list with a fallback, and nothing else.
   *
   * @dataProvider templates
   */
  public function testChecker(string $template, array $expected): void {
    $this->assertSame($expected, self::linesWithoutFallback($template));
  }

  /**
   * Templates and the lines the checker reports.
   */
  public static function templates(): array {
    return [
      'embed alone' => [
        '{% embed "@twigComponents/a.twig" %}{% endembed %}',
        [1],
      ],
      'include alone' => [
        "\n{% include '@twigComponents/a.twig' %}",
        [2],
      ],
      'extends alone' => [
        '{% extends "@twigComponents/a.twig" %}',
        [1],
      ],
      'function' => [
        '{{ include("@twigComponents/a.twig") }}',
        [1],
      ],
      'list without fallback' => [
        '{% embed ["@twigComponents/a.twig", "@twigComponents/b.twig"] %}',
        [1],
      ],
      'fallback first' => [
        '{% include ["@vactory_dashboard/a.twig", "@twigComponents/a.twig"] %}',
        [1],
      ],
      'list with fallback' => [
        '{% include ["@twigComponents/a.twig", "@vactory_dashboard/a.twig"] %}',
        [],
      ],
      'function with fallback' => [
        '{{ include(["@twigComponents/a.twig", "@vactory_dashboard/a.twig"]) }}',
        [],
      ],
      'comment' => [
        "{#\n * Fallback of @twigComponents/a.twig.\n #}",
        [],
      ],
      'no component' => [
        '{% include "@vactory_dashboard/a.twig" %}',
        [],
      ],
    ];
  }

  /**
   * Twig templates of the module.
   *
   * @param string $module
   *   The root of the module.
   *
   * @return \SplFileInfo[]
   *   The files.
   */
  private static function templateFiles(string $module): iterable {
    $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
      new \RecursiveDirectoryIterator($module, \FilesystemIterator::SKIP_DOTS),
      fn (\SplFileInfo $file) => !in_array($file->getFilename(), ['.git', 'node_modules', 'vendor'], TRUE),
    ));
    return new \CallbackFilterIterator($files, fn (\SplFileInfo $file) => str_ends_with($file->getFilename(), '.twig'));
  }

  /**
   * Lines of a template that name @twigComponents without a fallback.
   *
   * @param string $template
   *   The source of the template.
   *
   * @return int[]
   *   The line numbers.
   */
  private static function linesWithoutFallback(string $template): array {
    // Comments, kept line for line.
    $template = preg_replace_callback('/\{#.*?#\}/s', fn ($m) => str_repeat("\n", substr_count($m[0], "\n")), $template);
    // Lists whose last template is not a component: allowed.
    $template = preg_replace_callback('/\[[^\[\]]*\]/', function ($m) {
      preg_match_all('/"([^"]*)"|\'([^\']*)\'/', $m[0], $items);
      $last = end($items[0]);
      if ($last !== FALSE && !str_contains($last, '@twigComponents/')) {
        return str_replace('@twigComponents/', '', $m[0]);
      }
      return $m[0];
    }, $template);
    $lines = [];
    $offset = 0;
    while (($position = strpos($template, '@twigComponents/', $offset)) !== FALSE) {
      $lines[] = substr_count($template, "\n", 0, $position) + 1;
      $offset = $position + 1;
    }
    return array_values(array_unique($lines));
  }

}
