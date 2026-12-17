<?php

/**
 * Turns "http://" and "https://" URLs in rendered source lines into links.
 *
 * Input is one line of escaped HTML as produced by the syntax highlighter
 * (text plus balanced "<span />" tags). Only text outside of tags is
 * modified.
 */
final class DifferentialSourceLinkifier extends Phobject {

  public static function linkifyLine($html) {
    $is_html = false;
    if ($html instanceof PhutilSafeHTML) {
      $is_html = true;
      $html = $html->getHTMLContent();
    }

    $html = (string)$html;

    // Most lines contain no URL, so bail out before doing any real work.
    if (strpos($html, '://') !== false) {
      $html = self::linkifyHTML($html);
    }

    if ($is_html) {
      return phutil_safe_html($html);
    }

    return $html;
  }

  private static function linkifyHTML($html) {
    // Split into alternating text and tag segments. Even indexes are text,
    // odd indexes are tags.
    $parts = preg_split(
      '/(<[^>]*>)/',
      $html,
      -1,
      PREG_SPLIT_DELIM_CAPTURE);

    foreach ($parts as $key => $part) {
      if ($key % 2) {
        continue;
      }

      if (strpos($part, '://') === false) {
        continue;
      }

      // The text is HTML-escaped, so "<", ">", and quotes appear as
      // entities. Stop the URL at an entity which encodes a character that
      // can not appear in a URL (or which usually delimits one in source
      // code). "&amp;" is allowed, since it is common in query strings.
      //
      // Also stop at whitespace, control characters and the other
      // characters DifferentialChangesetParser marks as suspicious (DEL,
      // NBSP, ZWS). It later replaces those with "<span />" tags, which
      // must not end up inside the "href" attribute. The pattern works on
      // bytes rather than UTF-8 (the "u" flag fails on invalid UTF-8), so
      // NBSP ("\xC2\xA0") and ZWS ("\xE2\x80\x8B") are excluded as byte
      // sequences.
      $parts[$key] = preg_replace_callback(
        '((?<!\w)https?://'.
        '(?:'.
          '[^\x00-\x20\x7F<>"\'&\xC2\xE2]'.
          '|&(?!(?:lt|gt|quot|#0*39|#x0*27|apos);)'.
          '|\xC2(?!\xA0)'.
          '|\xE2(?!\x80\x8B)'.
        ')+)i',
        array(__CLASS__, 'renderLink'),
        $part);
    }

    return implode('', $parts);
  }

  private static function renderLink(array $matches) {
    $escaped = $matches[0];

    $raw = htmlspecialchars_decode($escaped, ENT_QUOTES | ENT_HTML5);

    $tail = '';

    // Don't link trailing punctuation, so text like "see http://x.y/z." does
    // the right thing. This mirrors "PhutilRemarkupHyperlinkRule".
    $trailing = null;
    if (preg_match('/[;,.:!?]+$/', $raw, $trailing)) {
      $tail = $trailing[0];
      $raw = substr($raw, 0, -strlen($tail));
    }

    // Don't link an unbalanced closing paren, so "(see http://x.y/z)" does
    // the right thing while "http://x.y/wiki/A_(b)" still links the paren.
    if (preg_match('/\\)$/', $raw) && (strpos($raw, '(') === false)) {
      $tail = ')'.$tail;
      $raw = substr($raw, 0, -1);
    }

    try {
      $uri = new PhutilURI($raw);
    } catch (Exception $ex) {
      return $escaped;
    }

    if (!strlen($uri->getDomain())) {
      return $escaped;
    }

    $link = phutil_tag(
      'a',
      array(
        'href' => $raw,
        'class' => 'differential-source-link',
        'target' => '_blank',
        'rel' => 'noreferrer noopener',
      ),
      $raw);

    return phutil_string_cast($link).phutil_escape_html($tail);
  }

}
