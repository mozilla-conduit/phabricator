<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * The definitions, declarations and IDL entries Searchfox knows for one
 * identifier, extracted from the JSON of an `id:` search.
 *
 * Searchfox matches `id:` searches case-insensitively and also returns uses,
 * subclasses and so on. Only entries whose symbol name matches the identifier
 * exactly are kept, and only the locations that tell a reviewer where a
 * symbol comes from.
 */
final class CodeNavSearchfoxResult extends Phobject {

  const TYPE_DEFINITION = 'def';
  const TYPE_DECLARATION = 'decl';
  const TYPE_IDL = 'idl';
  // A name for another type, e.g. "using nsAString = nsTSubstring<char16_t>;"
  // in C++. Searchfox lists these as "Aliases", not as definitions.
  const TYPE_ALIAS = 'alias';

  // Searchfox groups results by the kind of path they are in. Show product
  // code before generated, test and third-party code.
  private static $pathKindOrder = array(
    'normal',
    'generated',
    'test',
    'third_party',
  );

  private static $labelTypes = array(
    'Definitions' => self::TYPE_DEFINITION,
    'Declarations' => self::TYPE_DECLARATION,
    'IDL' => self::TYPE_IDL,
    'Aliases' => self::TYPE_ALIAS,
  );

  // Languages that can refer to each other's symbols are one language here,
  // e.g. C and C++, or Java and Kotlin. The separator is the one Searchfox
  // uses between the parts of a qualified name in that language.
  private static $languages = array(
    'cpp' => array(
      'name' => 'C++',
      'separator' => '::',
      'extensions' => array(
        'c', 'cc', 'cpp', 'cxx', 'c++', 'h', 'hh', 'hpp', 'hxx', 'h++',
        'inl', 'ipp', 'tcc', 'm', 'mm',
      ),
    ),
    'js' => array(
      'name' => 'JavaScript',
      'separator' => '.',
      'extensions' => array(
        'js', 'jsm', 'mjs', 'cjs', 'jsx', 'ts', 'mts', 'cts', 'tsx',
      ),
    ),
    'rust' => array(
      'name' => 'Rust',
      'separator' => '::',
      'extensions' => array('rs'),
    ),
    'python' => array(
      'name' => 'Python',
      'separator' => '.',
      'extensions' => array('py'),
    ),
    'jvm' => array(
      'name' => 'Java or Kotlin',
      'separator' => '.',
      'extensions' => array('java', 'kt', 'kts'),
    ),
  );

  private $entries = array();
  private $isIncomplete = false;

  /**
   * @param wild $response Decoded JSON of a Searchfox `id:` search.
   * @param string $name The identifier that was searched for.
   */
  public static function newFromResponse($response, $name) {
    $result = new self();

    if (!is_array($response)) {
      return $result;
    }

    // Searchfox reports "*limits*" when it stopped collecting results, and
    // "*timedout*" when the search ran out of time.
    if (idx($response, '*limits*') || idx($response, '*timedout*')) {
      $result->isIncomplete = true;
    }

    $path_kinds = array();
    foreach ($response as $key => $groups) {
      $key = (string)$key;
      if (is_array($groups) && strncmp($key, '*', 1) !== 0) {
        $path_kinds[] = $key;
      }
    }
    $order = array_flip(self::$pathKindOrder);
    usort($path_kinds, function ($a, $b) use ($order) {
      $a_order = idx($order, $a, count($order));
      $b_order = idx($order, $b, count($order));
      if ($a_order !== $b_order) {
        return $a_order - $b_order;
      }
      return strcmp($a, $b);
    });

    foreach ($path_kinds as $path_kind) {
      foreach ($response[$path_kind] as $label => $files) {
        $matches = null;
        if (!preg_match('/^(\w+) \((.+)\)\z/s', (string)$label, $matches)) {
          continue;
        }

        $type = idx(self::$labelTypes, $matches[1]);
        if (!$type) {
          continue;
        }

        $symbol = $matches[2];
        if (self::getSymbolBaseName($symbol) !== $name) {
          continue;
        }

        if (!is_array($files)) {
          continue;
        }

        foreach ($files as $file) {
          if (!is_array($file)) {
            continue;
          }

          $path = idx($file, 'path');
          $lines = idx($file, 'lines');
          if (!is_string($path) || !strlen($path) || !is_array($lines)) {
            continue;
          }

          foreach ($lines as $line) {
            if (!is_array($line)) {
              continue;
            }

            $number = idx($line, 'lno');
            if (!is_int($number) || $number < 1) {
              continue;
            }

            $result->entries[] = array(
              'type' => $type,
              'symbol' => $symbol,
              'path' => $path,
              'line' => $number,
              'pathKind' => $path_kind,
            );
          }
        }
      }
    }

    return $result;
  }

  /**
   * The language of a file, as a key of @{property:$languages}.
   *
   * @return string|null Null for files in other languages.
   */
  public static function getLanguageForPath($path) {
    $extension = phutil_utf8_strtolower(pathinfo($path, PATHINFO_EXTENSION));
    foreach (self::$languages as $key => $language) {
      if (in_array($extension, $language['extensions'], true)) {
        return $key;
      }
    }
    return null;
  }

  public static function getLanguageName($language) {
    return self::$languages[$language]['name'];
  }

  /**
   * The separator between the parts of a qualified name, e.g. "::" in C++
   * and "." in JavaScript.
   *
   * @param string|null $language A key of @{property:$languages}.
   * @return string|null Null for unknown languages.
   */
  public static function getSeparatorForLanguage($language) {
    if ($language === null || !isset(self::$languages[$language])) {
      return null;
    }
    return self::$languages[$language]['separator'];
  }

  /**
   * Keep only the entries in one language, e.g. so that a C++ identifier
   * doesn't show JavaScript definitions of the same name. IDL entries are
   * kept, since code in any language can implement or use an interface.
   *
   * @param string|null $language A key of @{property:$languages}, or null to
   *   keep everything.
   */
  public function newFilteredByLanguage($language) {
    $result = clone $this;
    if ($language === null) {
      return $result;
    }

    $result->entries = array();
    foreach ($this->entries as $entry) {
      if ($entry['type'] === self::TYPE_IDL ||
          self::getLanguageForPath($entry['path']) === $language) {
        $result->entries[] = $entry;
      }
    }

    return $result;
  }

  /**
   * Combine the results of several searches, e.g. for "Element" and
   * "dom::Element", without listing the same location twice.
   *
   * @param list<CodeNavSearchfoxResult> $results
   */
  public static function newMerged(array $results) {
    assert_instances_of($results, __CLASS__);

    $merged = new self();
    $seen = array();
    foreach ($results as $result) {
      if ($result->isIncomplete) {
        $merged->isIncomplete = true;
      }
      foreach ($result->entries as $entry) {
        $key = implode(
          "\0",
          array(
            $entry['type'],
            $entry['symbol'],
            $entry['path'],
            $entry['line'],
          ));
        if (!isset($seen[$key])) {
          $seen[$key] = true;
          $merged->entries[] = $entry;
        }
      }
    }

    return $merged;
  }

  /**
   * Split the entries into those for a qualified name written in the code,
   * e.g. "dom::Element", and all others. Both keep their order.
   *
   * @param string $qualified The qualified name, with the language's
   *   separator.
   * @param string $separator See @{method:getSeparatorForLanguage}.
   * @return pair<list<dict>, list<dict>> Matching and other entries.
   */
  public function partitionByQualifiedName($qualified, $separator) {
    $matching = array();
    $others = array();
    foreach ($this->entries as $entry) {
      if (self::isQualifiedMatch($entry['symbol'], $qualified, $separator)) {
        $matching[] = $entry;
      } else {
        $others[] = $entry;
      }
    }
    return array($matching, $others);
  }

  /**
   * Whether a symbol is the one a qualified name refers to, e.g.
   * "mozilla::dom::Element" for "dom::Element", but not
   * "mozilla::dom::OtherElement".
   */
  public static function isQualifiedMatch($symbol, $qualified, $separator) {
    if ($symbol === $qualified) {
      return true;
    }
    $suffix = $separator.$qualified;
    return (substr($symbol, -strlen($suffix)) === $suffix);
  }

  /**
   * The last component of a Searchfox symbol name, e.g. "Init" for
   * "mozilla::dom::Foo::Init" or "init" for "Foo.init".
   */
  public static function getSymbolBaseName($symbol) {
    $parts = preg_split('/::|\./', $symbol);
    return last($parts);
  }

  /**
   * @return list<dict> Entries with the keys "type", "symbol", "path", "line"
   *   and "pathKind", in display order.
   */
  public function getEntries() {
    return $this->entries;
  }

  public function getIsIncomplete() {
    return $this->isIncomplete;
  }

  public function toDictionary() {
    return array(
      'entries' => $this->entries,
      'isIncomplete' => $this->isIncomplete,
    );
  }

  public static function newFromDictionary(array $dictionary) {
    $result = new self();
    $entries = idx($dictionary, 'entries');
    $result->entries = is_array($entries) ? array_values($entries) : array();
    $result->isIncomplete = (bool)idx($dictionary, 'isIncomplete');
    return $result;
  }
}
