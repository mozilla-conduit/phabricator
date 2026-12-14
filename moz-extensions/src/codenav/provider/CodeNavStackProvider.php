<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Shows where the revision, or the stack it is part of, introduces, changes
 * and removes the symbol an identifier refers to, and where it is used.
 */
final class CodeNavStackProvider extends CodeNavProvider {

  const MAX_EVENTS = 8;
  const MAX_USES = 6;
  const MAX_TITLE_GLYPHS = 60;
  const MAX_POSSIBLE_KEYS = 2;

  public function getProviderName() {
    return pht('This Stack');
  }

  public function getProviderOrder() {
    return 1000;
  }

  public function isEnabledForRevision(CodeNavContext $context) {
    return $context->isAnalysisEnabled();
  }

  public function buildItems(CodeNavContext $context) {
    $occurrence = $context->getOccurrence();
    if ($occurrence && $occurrence['role'] === 'local') {
      return array();
    }

    $resolver = $context->getStackResolver();
    $label = (count($resolver->getParts()) > 1)
      ? pht('This Stack')
      : pht('This Revision');

    list($keys, $certainty) = self::chooseKeys(
      $resolver,
      $occurrence,
      $context->getName());

    $items = array();
    foreach ($keys as $key) {
      $description = $resolver->describe($key);
      if (!$description) {
        continue;
      }
      $items[] = CodeNavItem::newLabel(
        pht(
          '%s: %s',
          $label,
          CodeNavItem::symbol(CodeNavFileAnalysis::getDisplayName($key))));
      if ($certainty === CodeNavStackResolver::POSSIBLY) {
        $items[] = CodeNavItem::newMessage(
          pht('Possibly related: a symbol in the stack with this name.'),
          'fa-question-circle');
      }
      $description['uses'] = self::withoutClickedUse(
        $description['uses'],
        $context);
      $items = array_merge(
        $items,
        $this->buildDescription($description, $context));
    }

    $pending = $resolver->getPendingParts();
    if ($pending) {
      if (!$items) {
        $items[] = CodeNavItem::newLabel($label);
      }
      $items[] = CodeNavItem::newMessage(
        pht(
          'Not analyzed yet: %s. Reload in a minute.',
          implode(', ', ipull($pending, 'monogram'))),
        'fa-clock-o');
    }

    return $items;
  }

  /**
   * The symbols the stack changes that an identifier refers to, and how
   * sure that is.
   *
   * @param dict|null $occurrence What the analysis found at the identifier,
   *   or null if there is no analysis of it.
   * @return pair<list<string>, string|null>
   */
  public static function chooseKeys(
    CodeNavStackResolver $resolver,
    $occurrence,
    $name
  ) {
    // Without an analysis, symbols the stack changes that have this name
    // are all it has to go on.
    if (!$occurrence) {
      return array(
        array_slice($resolver->getKeysNamed($name), 0, self::MAX_POSSIBLE_KEYS),
        CodeNavStackResolver::POSSIBLY,
      );
    }

    $key = $occurrence['key'];
    if ($key !== null) {
      $certainty = CodeNavStackResolver::CERTAIN;
    } else {
      list($key, $certainty) = $resolver->resolve(
        $occurrence['resolved'],
        $occurrence['candidates']);
    }
    if ($key !== null) {
      $keys = $resolver->hasEvents($key) ? array($key) : array();
      return array($keys, $certainty);
    }

    // The analysis knows where a bare name can come from, and none of it is
    // in the stack. Only "x.mFoo" with an unknown type of "x" can be any
    // member with that name.
    if ($occurrence['role'] === 'member' && !$occurrence['candidates']) {
      $keys = $resolver->getKeysNamed($name, array('field', 'method'));
      return array(
        array_slice($keys, 0, self::MAX_POSSIBLE_KEYS),
        CodeNavStackResolver::POSSIBLY,
      );
    }

    return array(array(), null);
  }

  private function buildDescription(
    array $description,
    CodeNavContext $context
  ) {
    $items = array();

    $removed_by = $description['removedBy'];
    if ($removed_by) {
      if ($removed_by['depth'] === 0) {
        $message = pht('Used here, but removed by this revision.');
      } else {
        $message = pht(
          'Used here, but removed by %s.',
          $removed_by['monogram']);
      }
      $items[] = CodeNavItem::newMessage(
        $message,
        'fa-exclamation-triangle red');
    }

    $events = $description['events'];
    $clicked = self::getClickedPosition($context);
    foreach (array_slice($events, 0, self::MAX_EVENTS) as $event) {
      $items[] = self::newEventItem(
        $event,
        self::isEventAt($event, $clicked));
    }
    if (count($events) > self::MAX_EVENTS) {
      $items[] = CodeNavItem::newMessage(
        pht('%s more.', new PhutilNumber(count($events) - self::MAX_EVENTS)));
    }

    $uses = $description['uses'];
    foreach (array_slice($uses, 0, self::MAX_USES) as $use) {
      $items[] = self::newUseItem($use);
    }
    if (count($uses) > self::MAX_USES) {
      $items[] = CodeNavItem::newMessage(
        pht(
          'Used in %s more places.',
          new PhutilNumber(count($uses) - self::MAX_USES)));
    }

    return $items;
  }

  /**
   * @param dict $item An event of @{method:CodeNavStackResolver::describe}.
   * @param bool $is_clicked Whether the event is at the clicked identifier,
   *   e.g. the declaration a symbol was introduced with. The item then
   *   says what happened there, but doesn't link to it: the link would go
   *   where the viewer already is.
   */
  public static function newEventItem(array $item, $is_clicked = false) {
    $part = $item['part'];
    $event = $item['event'];
    $is_here = ($part['depth'] === 0);
    $where = $is_here ? null : self::getPartName($part);

    switch ($item['type']) {
      case CodeNavDiffSummary::EVENT_REMOVED:
        $title = $is_here ? pht('Removed here') : pht('Removed in %s', $where);
        $icon = 'fa-minus-circle';
        break;
      case CodeNavDiffSummary::EVENT_SIGNATURE:
        $title = $is_here
          ? pht('Signature changed here')
          : pht('Signature changed in %s', $where);
        $icon = 'fa-exchange';
        break;
      case CodeNavDiffSummary::EVENT_BODY:
        $title = $is_here ? pht('Changed here') : pht('Changed in %s', $where);
        $icon = 'fa-pencil';
        break;
      case CodeNavDiffSummary::EVENT_OVERLOAD:
        $title = $is_here
          ? pht('Overload added here')
          : pht('Overload added in %s', $where);
        $icon = 'fa-clone';
        break;
      default:
        $title = $is_here
          ? pht('Introduced here')
          : pht('Introduced in %s', $where);
        $icon = 'fa-plus-circle';
        break;
    }

    // Stored summaries may predate the end line.
    $target = self::newPartTarget(
      $part,
      $event['changesetID'],
      $event['side'],
      $event['line'])
      ->setEndLine(idx($event, 'endLine'));

    if ($is_clicked) {
      $result = CodeNavItem::newMessage($title, $icon);
    } else {
      $result = CodeNavItem::newLocation($title, $target)
        ->setIcon($icon)
        ->addDetail($event['path'].':'.$event['line']);
    }

    if ($item['type'] === CodeNavDiffSummary::EVENT_OVERLOAD &&
        isset($event['newSignature'])) {
      $result->addDetail(
        CodeNavItem::symbol($event['name'].$event['newSignature']));
    }

    if (isset($event['oldSignature'])) {
      $result->addDetail(
        pht(
          'Signature changed from %s to %s',
          CodeNavItem::symbol($event['name'].$event['oldSignature']),
          CodeNavItem::symbol($event['name'].$event['newSignature'])));
    }

    return $result;
  }

  /**
   * Where the clicked identifier is, as a changeset ID, side and line, or
   * null if that isn't known.
   *
   * @return dict|null
   */
  public static function getClickedPosition(CodeNavContext $context) {
    $changeset = $context->getChangeset();
    if (!$changeset || $context->getSide() === null ||
        $context->getLine() === null) {
      return null;
    }

    // The identifier found at the click is exact.
    $line = $context->getLine();
    $occurrence = $context->getOccurrence();
    if ($occurrence) {
      $line = $occurrence['line'];
    }

    return array(
      'changesetID' => (int)$changeset->getID(),
      'side' => $context->getSide(),
      'line' => $line,
    );
  }

  /**
   * Whether an event of this revision is at a position: definitions start
   * at the line of their name, so an event is at the clicked identifier if
   * that is on its first line.
   *
   * @param dict $item An event of @{method:CodeNavStackResolver::describe}.
   * @param dict|null $position See @{method:getClickedPosition}.
   */
  public static function isEventAt(array $item, $position) {
    if (!$position || $item['part']['depth'] !== 0) {
      return false;
    }
    $event = $item['event'];
    return ((int)$event['changesetID'] === $position['changesetID']) &&
      ($event['side'] === $position['side']) &&
      ((int)$event['line'] === $position['line']);
  }

  /**
   * Leave out the use that was clicked: an item pointing at the clicked
   * identifier itself says nothing. Other uses in this revision stay.
   *
   * @param list<dict> $uses Uses of @{method:CodeNavStackResolver::describe}.
   * @return list<dict>
   */
  public static function withoutClickedUse(
    array $uses,
    CodeNavContext $context
  ) {
    $changeset = $context->getChangeset();
    if (!$changeset || $context->getSide() !== 'new' ||
        $context->getLine() === null) {
      return $uses;
    }

    $changeset_id = (int)$changeset->getID();
    $line = $context->getLine();
    $col = $context->getColumn();

    // The clicked column may be off; the identifier found there is exact.
    $occurrence = $context->getOccurrence();
    if ($occurrence) {
      $line = $occurrence['line'];
      $col = $occurrence['col'];
    }

    $result = array();
    foreach ($uses as $use) {
      if ($use['part']['depth'] === 0) {
        $locations = array();
        foreach ($use['locations'] as $location) {
          $is_clicked = ((int)$location['changesetID'] === $changeset_id) &&
            ($location['line'] === $line) &&
            ($col === null || $location['col'] === $col);
          if (!$is_clicked) {
            $locations[] = $location;
          }
        }
        if (!$locations) {
          continue;
        }
        $use['locations'] = $locations;
      }
      $result[] = $use;
    }

    return $result;
  }

  /**
   * @param dict $use A use of @{method:CodeNavStackResolver::describe}.
   */
  public static function newUseItem(array $use) {
    $part = $use['part'];
    $locations = $use['locations'];
    $first = head($locations);

    $title = ($part['depth'] === 0)
      ? pht('Used here')
      : pht('Used in %s', self::getPartName($part));

    $location = $first['path'].':'.$first['line'];
    if (count($locations) > 1) {
      $location = pht(
        '%s and %s more',
        $location,
        new PhutilNumber(count($locations) - 1));
    }

    $target = self::newPartTarget(
      $part,
      $first['changesetID'],
      'new',
      $first['line']);

    $result = CodeNavItem::newLocation($title, $target)
      ->setIcon('fa-share');

    $enclosing = $use['enclosing'];
    if ($enclosing !== null) {
      $result->addDetail(
        pht(
          'Inside %s',
          CodeNavItem::symbol(
            CodeNavFileAnalysis::getFunctionDisplayName($enclosing))));
    }

    return $result->addDetail($location);
  }

  private static function getPartName(array $part) {
    $title = id(new PhutilUTF8StringTruncator())
      ->setMaximumGlyphs(self::MAX_TITLE_GLYPHS)
      ->truncateString($part['title']);
    return pht('%s: %s', $part['monogram'], $title);
  }

  private static function newPartTarget(
    array $part,
    $changeset_id,
    $side,
    $line
  ) {
    return id(new CodeNavDiffTarget())
      ->setRevisionID($part['revisionID'])
      ->setDiffID($part['diffID'])
      ->setChangesetID($changeset_id)
      ->setSide($side)
      ->setLine($line);
  }
}
