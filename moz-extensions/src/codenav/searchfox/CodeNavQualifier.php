<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Finds the qualifier written in front of an identifier, e.g. "dom" in
 * "dom::Element", which says which of the symbols with the name the code
 * means.
 *
 * Only languages where a qualifier is always a scope (a namespace, class or
 * module) are supported. In languages like JavaScript, "a.b" usually reads a
 * property of a variable, and "a" says nothing about where "b" is defined.
 */
final class CodeNavQualifier extends Phobject {

  // Leading path parts in Rust that are relative to the current module, and
  // so not part of the symbol names Searchfox shows.
  private static $rustRelativeParts = array(
    'crate' => true,
    'self' => true,
    'super' => true,
    'Self' => true,
  );

  /**
   * @param string $before The text before the identifier on its line.
   * @param string|null $language See
   *   @{method:CodeNavSearchfoxResult::getLanguageForPath}.
   * @return string|null The qualifier with the language's separator, e.g.
   *   "mozilla::dom", or null if there is none.
   */
  public static function getQualifier($before, $language) {
    $separator = CodeNavSearchfoxResult::getSeparatorForLanguage($language);
    if ($separator !== '::') {
      return null;
    }

    $matches = null;
    if (!preg_match('/((?:[A-Za-z_]\w*\s*::\s*)+)\z/', $before, $matches)) {
      return null;
    }

    $parts = preg_split('/\s*::\s*/', trim($matches[1]), -1,
      PREG_SPLIT_NO_EMPTY);

    if ($language === 'rust') {
      while ($parts && isset(self::$rustRelativeParts[head($parts)])) {
        array_shift($parts);
      }
    }

    if (!$parts) {
      return null;
    }

    return implode($separator, $parts);
  }

  /**
   * The qualified name to look up for an identifier, e.g. "dom::Element".
   *
   * @return string|null Null if the code has no qualifier.
   */
  public static function getQualifiedName($name, $before, $language) {
    $qualifier = self::getQualifier($before, $language);
    if ($qualifier === null) {
      return null;
    }

    $separator = CodeNavSearchfoxResult::getSeparatorForLanguage($language);
    return $qualifier.$separator.$name;
  }
}
