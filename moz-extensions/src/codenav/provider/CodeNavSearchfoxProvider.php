<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Shows where Searchfox says an identifier is defined and declared, with
 * links to search for it.
 */
final class CodeNavSearchfoxProvider extends CodeNavProvider {

  const MAX_ENTRIES = 8;

  // At most this many qualified names are looked up in addition to the
  // name. Each counts against the viewer's rate limit.
  const MAX_LOOKUPS = 8;

  public function getProviderName() {
    return pht('Searchfox');
  }

  public function getProviderOrder() {
    return 2000;
  }

  public function isEnabledForRevision(CodeNavContext $context) {
    return (bool)$this->newSearchfox($context);
  }

  public function buildItems(CodeNavContext $context) {
    $searchfox = $this->newSearchfox($context);
    if (!$searchfox) {
      return array();
    }

    $name = $context->getName();
    $path = $context->getChangeset()->getFilename();
    $language = CodeNavSearchfoxResult::getLanguageForPath($path);

    $items = array();
    $items[] = CodeNavItem::newLabel(pht('Searchfox'));

    $occurrence = $context->getOccurrence();
    if ($occurrence && $occurrence['role'] === 'local') {
      // Searchfox's symbols with this name are unrelated to a local.
      $items[] = CodeNavItem::newMessage(
        pht('A local variable, declared in this file.'));
      return array_merge($items, $this->buildSearchItems($searchfox, $name));
    }

    try {
      $items = array_merge(
        $items,
        $this->buildEntryItems(
          $searchfox,
          $name,
          $this->getQualifiedNames($context, $language),
          $language));
    } catch (PhabricatorSystemActionRateLimitException $ex) {
      $items[] = CodeNavItem::newMessage(
        pht('Too many lookups. Try a search instead.'));
    } catch (CodeNavSearchfoxUnavailableException $ex) {
      $items[] = CodeNavItem::newMessage(
        pht('Searchfox is not responding. Try a search instead.'));
    } catch (Exception $ex) {
      MozLogger::log(
        'Searchfox lookup failed',
        'codenav.searchfox.error',
        array('Fields' => array(
          'tree' => $searchfox->getTree(),
          'error' => $ex->getMessage(),
        )));

      $items[] = CodeNavItem::newMessage(
        pht('Searchfox did not respond. Try a search instead.'));
    }

    return array_merge($items, $this->buildSearchItems($searchfox, $name));
  }

  private function buildSearchItems(CodeNavSearchfox $searchfox, $name) {
    $uris = $searchfox->getURIs();
    return array(
      CodeNavItem::newLink(
        pht('Search for identifier %s', CodeNavItem::symbol($name)),
        $uris->getIdentifierSearchURI($name),
        'fa-search')
        ->setIsExternal(true),
      CodeNavItem::newLink(
        pht('Search for text %s', CodeNavItem::symbol($name)),
        $uris->getTextSearchURI($name),
        'fa-font')
        ->setIsExternal(true),
    );
  }

  /**
   * Qualified names the identifier may refer to, most likely first: the
   * symbol the analysis resolved it to, or its candidates in the
   * language's lookup order. Without an analysis, the qualifier written
   * before it, e.g. "dom::Element".
   *
   * @return list<string> Without the language prefix of symbol keys.
   */
  public static function getQualifiedNames(CodeNavContext $context, $language) {
    $occurrence = $context->getOccurrence();
    if ($occurrence) {
      $keys = array();
      foreach (array($occurrence['key'], $occurrence['resolved']) as $key) {
        if ($key !== null) {
          $keys[] = $key;
        }
      }
      if (!$keys) {
        $keys = $occurrence['candidates'];
      }
      $names = array();
      foreach ($keys as $key) {
        $qualified = preg_replace('/\A\w+:/', '', $key);
        // A bare name is looked up anyway.
        if ($qualified !== $context->getName()) {
          $names[$qualified] = $qualified;
        }
      }
      return array_values($names);
    }

    $qualified = CodeNavQualifier::getQualifiedName(
      $context->getName(),
      $context->getTextBefore(),
      $language);
    return ($qualified !== null) ? array($qualified) : array();
  }

  private function newSearchfox(CodeNavContext $context) {
    return CodeNavSearchfox::newForRevision(
      $context->getViewer(),
      $context->getRevision(),
      $context->getRepository());
  }

  /**
   * Look up the name, and if that doesn't settle which symbol it is, the
   * qualified names it may refer to. Show what the first qualified name with
   * matches matches first.
   */
  private function buildEntryItems(
    CodeNavSearchfox $searchfox,
    $name,
    array $qualified_names,
    $language
  ) {
    $bare = $searchfox->lookupIdentifiers(array($name));
    $bare = head($bare);
    if (!($bare instanceof CodeNavSearchfoxResult)) {
      throw $bare;
    }

    $results = array($bare);
    $lookups = self::getQualifiedLookups(
      $bare->newFilteredByLanguage($language),
      $qualified_names,
      $language);
    if ($lookups) {
      // Searchfox is asked about all of them at once. A failed lookup only
      // loses its results.
      foreach ($searchfox->lookupIdentifiers($lookups) as $result) {
        if ($result instanceof CodeNavSearchfoxResult) {
          $results[] = $result;
        }
      }
    }

    $merged = CodeNavSearchfoxResult::newMerged($results);
    list($matching, $others) = self::rankEntries(
      $merged->newFilteredByLanguage($language),
      $qualified_names,
      $language);

    if (!$matching && !$others) {
      return array(
        CodeNavItem::newMessage(
          self::getNothingFoundMessage($merged, $language)),
      );
    }

    $tree = $searchfox->getTree();
    $items = array();
    $shown = 0;

    foreach ($matching as $entry) {
      if ($shown++ >= self::MAX_ENTRIES) {
        break;
      }
      $items[] = $this->newEntryItem($tree, $entry);
    }

    if ($matching && $others) {
      $items[] = CodeNavItem::newLabel(
        pht(
          'Other symbols named %s (%s)',
          CodeNavItem::symbol($name),
          new PhutilNumber(count($others))));
    }

    foreach ($others as $entry) {
      if ($shown++ >= self::MAX_ENTRIES) {
        break;
      }
      $items[] = $this->newEntryItem($tree, $entry);
    }

    $remaining = count($matching) + count($others) - self::MAX_ENTRIES;
    if ($remaining > 0) {
      $items[] = CodeNavItem::newMessage(
        pht('%s more, search to see all.', new PhutilNumber($remaining)));
    }

    return $items;
  }

  /**
   * Qualified names to look up after the bare name. Searchfox stops at its
   * result limit, so for a common name like "Element" the symbol that is
   * meant may be missing from the bare name's results, and only be found by
   * its qualified name. Complete results already have every symbol with the
   * name, so qualified lookups only make sense for incomplete ones, and only
   * for the qualified names ranked before the first one that matched.
   *
   * @param CodeNavSearchfoxResult $bare The bare name's results, in the
   *   clicked file's language.
   * @param list<string> $qualified_names See @{method:getQualifiedNames}.
   * @return list<string> At most @{const:MAX_LOOKUPS} names.
   */
  public static function getQualifiedLookups(
    CodeNavSearchfoxResult $bare,
    array $qualified_names,
    $language
  ) {
    if (!$bare->getIsIncomplete()) {
      return array();
    }

    $separator = CodeNavSearchfoxResult::getSeparatorForLanguage($language);
    $lookups = array();
    foreach ($qualified_names as $qualified) {
      list($matching) = $bare->partitionByQualifiedName($qualified, $separator);
      if ($matching) {
        break;
      }
      $lookups[] = $qualified;
    }
    return array_slice($lookups, 0, self::MAX_LOOKUPS);
  }

  /**
   * Split results into the entries of the first qualified name with
   * matches, in order, and all others.
   *
   * @return pair<list<dict>, list<dict>>
   */
  public static function rankEntries(
    CodeNavSearchfoxResult $result,
    array $qualified_names,
    $language
  ) {
    $separator = CodeNavSearchfoxResult::getSeparatorForLanguage($language);
    foreach ($qualified_names as $qualified) {
      list($matching, $others) = $result->partitionByQualifiedName(
        $qualified,
        $separator);
      if ($matching) {
        return array($matching, $others);
      }
    }
    return array(array(), $result->getEntries());
  }

  /**
   * What to say when nothing in the clicked file's language was found.
   *
   * @param CodeNavSearchfoxResult $result The results in every language.
   */
  public static function getNothingFoundMessage(
    CodeNavSearchfoxResult $result,
    $language
  ) {
    // Searchfox stops at its result limit, often because of the uses of a
    // common name. That only hid the definitions if it found none at all,
    // not if it found some in another language.
    if ($result->getIsIncomplete() && !$result->getEntries()) {
      return pht('Too many results for an exact match.');
    }

    if ($language !== null) {
      return pht(
        'No %s definition found.',
        CodeNavSearchfoxResult::getLanguageName($language));
    }

    return pht('No definition found.');
  }

  private function newEntryItem($tree, array $entry) {
    $location = $entry['path'].':'.$entry['line'];
    if ($entry['pathKind'] !== 'normal') {
      $location = pht('%s (%s)', $location, $entry['pathKind']);
    }

    $target = id(new CodeNavSearchfoxTarget())
      ->setTree($tree)
      ->setPath($entry['path'])
      ->setLine($entry['line']);

    return CodeNavItem::newLocation($this->getEntryTitle($entry), $target)
      ->addDetail($location);
  }

  private function getEntryTitle(array $entry) {
    switch ($entry['type']) {
      case CodeNavSearchfoxResult::TYPE_DECLARATION:
        return pht('Declaration of %s', CodeNavItem::symbol($entry['symbol']));
      case CodeNavSearchfoxResult::TYPE_ALIAS:
        return pht('Alias %s', CodeNavItem::symbol($entry['symbol']));
      case CodeNavSearchfoxResult::TYPE_IDL:
        return pht('IDL of %s', CodeNavItem::symbol($entry['symbol']));
      default:
        return pht('Definition of %s', CodeNavItem::symbol($entry['symbol']));
    }
  }
}
