/**
 * @provides javelin-behavior-codenav-reveal
 */

// Popover items link to lines of diffs, as "#C123NL45" (changeset 123, new
// line 45), on this page or after "/D12?id=34". The diff view only shows
// lines near changes, and hides the rest behind "Show 20 Lines" links, so
// such a line may have no element to go to. This shows it: it loads the
// hidden lines around it the way those links do, then scrolls to it.
//
// Changesets render lazily, so a line on a page that is still loading is
// waited for.
//
// The resource map can't express dependencies on core resources, so
// CodeNavEventListener requires "phabricator-diff-changeset" before
// initializing this.
JX.behavior('codenav-reveal', function(config, statics) {

  // With Quicksand, a new page may have a line to go to in its URL.
  if (statics.installed) {
    statics.seekHash();
    return;
  }
  statics.installed = true;

  var anchorPattern = /^#?(C(\d+)([NO])L(\d+))$/;
  var idPattern = /^C(\d+)([NO])L(\d+)$/;

  // Lines shown on either side of the line, when hidden lines are loaded.
  var revealContext = 10;

  // How long to wait for a line, in milliseconds: its changeset may still
  // have to render, and hidden lines have to load.
  var seekTimeout = 20000;
  var seekInterval = 150;

  var seeking = null;
  var seekTimer = null;

  function parseAnchor(anchor) {
    var match = anchorPattern.exec(anchor || '');
    if (!match) {
      return null;
    }
    return {
      id: match[1],
      changesetID: match[2],
      side: match[3],
      line: parseInt(match[4], 10)
    };
  }

  function findChangeset(changeset_id) {
    var nodes = JX.DOM.scry(document.body, 'div', 'differential-changeset');
    for (var ii = 0; ii < nodes.length; ii++) {
      var data = JX.Stratcom.getData(nodes[ii]);
      if (String(data.right) === changeset_id ||
          String(data.left) === changeset_id) {
        return nodes[ii];
      }
    }
    return null;
  }

  // The line number a row has in a changeset, on a side ("N" or "O"), or
  // null. When two diffs are compared, both columns have "N" lines, of
  // different changesets.
  function getRowLine(row, target) {
    var cells = row.querySelectorAll('[id]');
    for (var ii = 0; ii < cells.length; ii++) {
      var match = idPattern.exec(cells[ii].id);
      if (match && match[1] === target.changesetID &&
          match[2] === target.side) {
        return parseInt(match[3], 10);
      }
    }
    return null;
  }

  // The hidden lines a row of "Show more" links stands for, on the target's
  // side, as {top, len, first}: "top" and "len" are the rows the links
  // name, "first" is the line number of the first one. Hidden rows are
  // unchanged lines, so each is one line on both sides, and lines are
  // counted from the nearest shown line on that side.
  function getHiddenLines(row, target) {
    var links = JX.DOM.scry(row, 'a', 'show-more');
    if (!links.length) {
      // Already loading.
      return null;
    }
    var range = JX.Stratcom.getData(links[0]).range || '';
    var match = /^(\d+)-(\d+)/.exec(range);
    if (!match) {
      return null;
    }
    var top = parseInt(match[1], 10);
    var len = parseInt(match[2], 10);

    var node;
    var line;
    for (node = row.previousElementSibling; node;
        node = node.previousElementSibling) {
      line = getRowLine(node, target);
      if (line !== null) {
        return {top: top, len: len, first: line + 1};
      }
    }
    for (node = row.nextElementSibling; node;
        node = node.nextElementSibling) {
      line = getRowLine(node, target);
      if (line !== null) {
        return {top: top, len: len, first: line - len};
      }
    }
    return null;
  }

  // Start loading the hidden lines around a line. Returns false if no
  // hidden lines include it, or they can't be loaded now.
  function loadHiddenLine(target) {
    if (!JX.DiffChangeset) {
      return false;
    }
    var changeset = findChangeset(target.changesetID);
    if (!changeset) {
      return false;
    }

    // A large diff shows its files folded, as a "Load File" button, until
    // they are loaded. Load the file first; its lines are looked for again
    // once it has rendered. Loading needs the changeset list, which
    // "differential-populate" sets up.
    var manager = JX.DiffChangeset.getForNode(changeset);
    if (!manager.isLoaded()) {
      if (manager.getChangesetList()) {
        manager.load();
      }
      return false;
    }

    var rows = JX.DOM.scry(changeset, 'tr', 'context-target');
    for (var ii = 0; ii < rows.length; ii++) {
      var hidden = getHiddenLines(rows[ii], target);
      if (!hidden) {
        continue;
      }
      var offset = target.line - hidden.first;
      if (offset < 0 || offset >= hidden.len) {
        continue;
      }

      var index = hidden.top + offset;
      var start = Math.max(hidden.top, index - revealContext);
      var end = Math.min(hidden.top + hidden.len, index + revealContext + 1);
      manager.loadContext(
        hidden.top + '-' + hidden.len + '/' + start + '-' + (end - start),
        rows[ii]);
      return true;
    }
    return false;
  }

  function showLine(number) {
    var row = number.parentNode;
    var viewport = JX.Vector.getViewport();
    var y = JX.$V(number).y - Math.floor(viewport.y / 3);
    JX.DOM.scrollToPosition(JX.Vector.getScroll().x, Math.max(0, y));

    // Flash the line, so it's clear which one it is.
    JX.DOM.alterClass(row, 'codenav-reveal-flash', false);
    // Reading the size restarts the animation of a line flashed before.
    row.getBoundingClientRect();
    JX.DOM.alterClass(row, 'codenav-reveal-flash', true);
  }

  function seekStep() {
    seekTimer = null;
    if (!seeking) {
      return;
    }

    var number = document.getElementById(seeking.id);
    if (number) {
      seeking = null;
      showLine(number);
      return;
    }

    if (!seeking.loading) {
      seeking.loading = loadHiddenLine(seeking);
    }

    if (new Date().getTime() > seeking.until) {
      seeking = null;
      return;
    }
    seekTimer = setTimeout(seekStep, seekInterval);
  }

  function seek(target) {
    target.until = new Date().getTime() + seekTimeout;
    target.loading = false;
    seeking = target;
    if (seekTimer !== null) {
      clearTimeout(seekTimer);
    }
    seekStep();
  }

  statics.seekHash = function() {
    var target = parseAnchor(window.location.hash);
    if (target) {
      seek(target);
    }
  };

  // Links to lines on this page.
  JX.Stratcom.listen('click', 'codenav-item', function(e) {
    var raw = e.getRawEvent();
    if (raw.button !== 0 ||
        raw.ctrlKey || raw.metaKey || raw.shiftKey || raw.altKey) {
      return;
    }

    var link = e.getNode('codenav-item');
    var href = link.getAttribute('href') || '';
    if (href.charAt(0) !== '#') {
      return;
    }
    var target = parseAnchor(href);
    if (!target) {
      return;
    }

    e.prevent();
    if (window.history && window.history.replaceState) {
      window.history.replaceState(window.history.state, '', href);
    }
    seek(target);
  });

  // Scrolling meanwhile stops waiting for a line, so the page doesn't jump
  // away from what the viewer turned to.
  var stopSeeking = function() {
    seeking = null;
  };
  window.addEventListener('wheel', stopSeeking, {passive: true});
  window.addEventListener('touchmove', stopSeeking, {passive: true});
  window.addEventListener('keydown', stopSeeking);

  statics.seekHash();
});
