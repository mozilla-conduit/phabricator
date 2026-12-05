<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Renders a peek: a small unified diff of a snippet, with old and new line
 * numbers, removed and added rows coloured like the diff view colours them,
 * and code highlighted like the diff view highlights it.
 *
 * Like the diff view, each side is highlighted as one piece and then split
 * into lines, so tokens that span lines, e.g. block comments, come out
 * right as far as the snippet shows them.
 */
final class CodeNavPeekView extends AphrontView {

  private $path;
  private $oldPath;
  private $monogram;
  private $snippet;
  private $message;

  public function setPath($path) {
    $this->path = $path;
    return $this;
  }

  /**
   * The path on the old side, if the file was moved or copied.
   */
  public function setOldPath($old_path) {
    $this->oldPath = $old_path;
    return $this;
  }

  /**
   * The revision the diff belongs to, e.g. "D7".
   */
  public function setMonogram($monogram) {
    $this->monogram = $monogram;
    return $this;
  }

  public function setSnippet(CodeNavPeekSnippet $snippet) {
    $this->snippet = $snippet;
    return $this;
  }

  /**
   * Show a note instead of code, e.g. that the code isn't available.
   */
  public function setMessage($message) {
    $this->message = $message;
    return $this;
  }

  public function render() {
    if (!$this->snippet) {
      return phutil_tag(
        'div',
        array('class' => 'codenav-peek codenav-peek-message'),
        array($this->renderHeader(), $this->message));
    }

    $snippet = $this->snippet;
    $rows = $snippet->getRows();

    $old_path = phutil_nonempty_string($this->oldPath)
      ? $this->oldPath
      : $this->path;
    $old_code = $this->highlightSide($rows, 'old', $old_path);
    $new_code = $this->highlightSide($rows, 'new', $this->path);

    $table_rows = array();
    $table_rows[] = $this->renderMoreRow(false);
    foreach ($rows as $index => $row) {
      switch ($row['type']) {
        case CodeNavPeekSnippet::TYPE_REMOVED:
          $class = 'codenav-peek-removed';
          $code = $old_code[$index];
          break;
        case CodeNavPeekSnippet::TYPE_ADDED:
          $class = 'codenav-peek-added';
          $code = $new_code[$index];
          break;
        default:
          $class = 'codenav-peek-context';
          $code = $new_code[$index];
          break;
      }
      if ($snippet->isTargetRow($row)) {
        $class .= ' codenav-peek-target';
      }

      $table_rows[] = phutil_tag(
        'tr',
        array('class' => $class),
        array(
          $this->renderNumber($row['old']),
          $this->renderNumber($row['new']),
          phutil_tag(
            'td',
            array('class' => 'codenav-peek-marker'),
            ($row['type'] === CodeNavPeekSnippet::TYPE_CONTEXT)
              ? null
              : $row['type']),
          phutil_tag('td', array('class' => 'codenav-peek-line'), $code),
        ));
    }

    $table_rows[] = $this->renderMoreRow(true);

    $note = null;
    if ($snippet->getIsIncomplete()) {
      $note = phutil_tag(
        'div',
        array('class' => 'codenav-peek-note'),
        pht('The diff doesn\'t show the rest.'));
    }

    return phutil_tag(
      'div',
      array('class' => 'codenav-peek'),
      array(
        $this->renderHeader(),
        phutil_tag(
          'div',
          array('class' => 'codenav-peek-scroll'),
          phutil_tag(
            'table',
            array('class' => 'codenav-peek-diff remarkup-code'),
            $table_rows)),
        $note,
      ));
  }

  /**
   * A row with links that show more rows above or below, like the links
   * between hunks in the diff view. Each link asks for the snippet again,
   * with as many rows above and below as it should then have.
   *
   * @param bool $is_below Whether the row goes below the rows shown.
   */
  private function renderMoreRow($is_below) {
    $snippet = $this->snippet;

    if ($is_below) {
      $more = $snippet->getMoreBelow();
      $has_gap = $snippet->getHasGapBelow();
    } else {
      $more = $snippet->getMoreAbove();
      $has_gap = $snippet->getHasGapAbove();
    }

    if (!$more) {
      if (!$has_gap) {
        return null;
      }
      $content = pht('Context not available.');
    } else {
      $links = array();
      if ($more > CodeNavPeekSnippet::MORE_ROWS) {
        // The diff view's strings, so they are translated the same way.
        $count = new PhutilNumber(CodeNavPeekSnippet::MORE_ROWS);
        $text = $is_below
          ? pht("\xE2\x96\xBC Show %s Line(s)", $count)
          : pht("\xE2\x96\xB2 Show %s Line(s)", $count);
        $links[] = $this->renderMoreLink(
          $is_below,
          CodeNavPeekSnippet::MORE_ROWS,
          $text);
      }
      if ($more <= CodeNavPeekSnippet::MAX_ALL_ROWS) {
        $links[] = $this->renderMoreLink(
          $is_below,
          $more,
          pht('Show All %s Line(s)', new PhutilNumber($more)));
      }
      $content = phutil_implode_html(" \xE2\x80\xA2 ", $links);
    }

    return phutil_tag(
      'tr',
      array('class' => 'codenav-peek-more'),
      phutil_tag('td', array('colspan' => 4), $content));
  }

  private function renderMoreLink($is_below, $count, $text) {
    $above = $this->snippet->getAbove();
    $below = $this->snippet->getBelow();
    if ($is_below) {
      $below += $count;
    } else {
      $above += $count;
    }

    // The popover is a dropdown menu, which closes when a link in it is
    // clicked, unless the link says to keep it open.
    return javelin_tag(
      'a',
      array(
        'href' => '#',
        'sigil' => 'keep-open',
        'class' => 'codenav-peek-expand',
        'data-above' => $above,
        'data-below' => $below,
        'data-direction' => $is_below ? 'below' : 'above',
      ),
      $text);
  }

  private function renderNumber($number) {
    return phutil_tag('td', array('class' => 'codenav-peek-number'), $number);
  }

  private function renderHeader() {
    if (!phutil_nonempty_string($this->path)) {
      return null;
    }

    $parts = array();
    if (phutil_nonempty_string($this->monogram)) {
      $parts[] = $this->monogram;
      $parts[] = " \xC2\xB7 ";
    }
    $parts[] = phutil_tag('code', array(), $this->path);

    return phutil_tag('div', array('class' => 'codenav-peek-header'), $parts);
  }

  /**
   * Highlight the rows on one side as one piece.
   *
   * @return map<int, PhutilSafeHTML> Highlighted code by row index, for the
   *   rows on that side.
   */
  private function highlightSide(array $rows, $side, $path) {
    $indexes = array();
    $source = array();
    foreach ($rows as $index => $row) {
      if ($row[$side] !== null) {
        $indexes[] = $index;
        $source[] = $row['text'];
      }
    }
    if (!$indexes) {
      return array();
    }

    $highlighted = PhabricatorSyntaxHighlighter::highlightWithFilename(
      (string)$path,
      implode("\n", $source));

    // The highlighted HTML is safe; escaping it returns it as it is.
    $lines = phutil_split_lines(phutil_escape_html($highlighted), false);

    $result = array();
    foreach ($indexes as $position => $index) {
      $result[$index] = phutil_safe_html(idx($lines, $position, ''));
    }
    return $result;
  }
}
