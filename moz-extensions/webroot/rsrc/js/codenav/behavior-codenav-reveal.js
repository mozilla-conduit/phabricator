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
// Next to the "Show 20 Lines" links, it also adds links that show all of
// a function (or class) the diff changes, where hidden lines cut through
// it, from the analysis of the diff.
//
// The resource map can't express dependencies on core resources, so
// CodeNavEventListener requires "phabricator-diff-changeset" before
// initializing this.
JX.behavior('codenav-reveal', function(config, statics) {

  // Quicksand keeps pages it has shown, and shows them again without
  // running their behaviors, so each page's configuration is kept by page.
  var page_id = JX.Quicksand ? JX.Quicksand.getCurrentPageID() : null;
  statics.pages = statics.pages || {};
  statics.pages[page_id] = config;
  statics.pageID = page_id;

  // With Quicksand, a new page may have a line to go to in its URL.
  if (statics.installed) {
    statics.resetScopeQueue();
    statics.seekHash();
    statics.applyScopeLinks();
    return;
  }
  statics.installed = true;

  function getConfig() {
    return statics.pages[statics.pageID] || null;
  }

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

  // Changeset ID => its functions and classes by side, as lists of
  // [line, endLine, kind, label] (see CodeNavScopeRanges), or null while
  // they load or if they can't be.
  var scopes = {};

  // Rows of "Show more" links already given links of their own.
  var linkedRows = new WeakSet();

  // Changesets are asked for in batches of the page's diff, one request
  // after another, so a revision with many files makes few requests:
  // the IDs still to ask for, in page order, and whether a request is out.
  // Each page's queue is its own: one request is for one diff.
  var scopeQueue = [];
  var scopeLoading = false;
  var scopeBatchSize = 50;
  // How many times a request failed, or found the diff not analyzed yet,
  // e.g. right after it was uploaded. The diff is analyzed as a whole, so
  // this counts for all of its changesets.
  var scopeAttempts = 0;
  var maxScopeAttempts = 8;
  // Which page the queue is for: answers for another page are dropped.
  var scopeGeneration = 0;

  function resetScopeQueue() {
    for (var ii = 0; ii < scopeQueue.length; ii++) {
      delete scopes[scopeQueue[ii]];
    }
    scopeQueue = [];
    scopeLoading = false;
    scopeAttempts = 0;
    scopeGeneration++;
  }
  statics.resetScopeQueue = resetScopeQueue;

  function queueScopes(changeset_id) {
    scopes[changeset_id] = null;
    scopeQueue.push(changeset_id);
  }

  function loadScopes(page_config) {
    if (scopeLoading || !scopeQueue.length) {
      return;
    }
    scopeLoading = true;
    var batch = scopeQueue.splice(0, scopeBatchSize);
    var generation = scopeGeneration;

    // Asked for again later, less and less often: the diff view is
    // complete without these links meanwhile. Batches after it wait.
    var retry = function() {
      if (generation !== scopeGeneration) {
        return;
      }
      scopeAttempts++;
      if (scopeAttempts >= maxScopeAttempts) {
        return;
      }
      setTimeout(function() {
        if (generation !== scopeGeneration) {
          return;
        }
        scopeQueue = batch.concat(scopeQueue);
        scopeLoading = false;
        loadScopes(page_config);
      }, 5000 * Math.pow(2, scopeAttempts - 1));
    };

    var request = new JX.Request(page_config.scopesURI, function(response) {
      if (generation !== scopeGeneration) {
        return;
      }
      if (response.pending) {
        retry();
        return;
      }
      var found = response.changesets || {};
      for (var ii = 0; ii < batch.length; ii++) {
        var result = found[batch[ii]] || {};
        scopes[batch[ii]] = result.scopes || {};
      }
      scopeLoading = false;
      applyScopeLinks();
    });
    request.listen('error', retry);
    request.setData({changesetIDs: batch.join(',')});
    request.send();
  }

  function applyScopeLinks() {
    var page_config = getConfig();
    if (!page_config || !page_config.scopesURI || !JX.DiffChangeset) {
      return;
    }

    var changesets = JX.DOM.scry(
      document.body,
      'div',
      'differential-changeset');
    for (var ii = 0; ii < changesets.length; ii++) {
      var changeset = changesets[ii];
      var data = JX.Stratcom.getData(changeset);
      // Analyses are of a diff's own changesets, not of comparisons of two
      // diffs.
      if (!data.right || data.left !== data.right) {
        continue;
      }

      // Asked for even before it renders, with the rest of the page's.
      var changeset_id = String(data.right);
      if (!scopes.hasOwnProperty(changeset_id)) {
        queueScopes(changeset_id);
      }

      var rows = JX.DOM.scry(changeset, 'tr', 'context-target');
      var waiting = [];
      for (var jj = 0; jj < rows.length; jj++) {
        if (!linkedRows.has(rows[jj]) &&
            JX.DOM.scry(rows[jj], 'a', 'show-more').length) {
          waiting.push(rows[jj]);
        }
      }
      if (!waiting.length || !scopes[changeset_id]) {
        continue;
      }

      for (var kk = 0; kk < waiting.length; kk++) {
        linkedRows.add(waiting[kk]);
        addScopeLinks(changeset, waiting[kk], changeset_id,
          scopes[changeset_id]);
      }
    }
    loadScopes(page_config);
  }
  statics.applyScopeLinks = applyScopeLinks;

  // The innermost range that includes a line and some of the hidden lines
  // from "first" to "last", or null. A function that ends right before
  // hidden lines doesn't count: the class around it may.
  function getInnermostRange(ranges, line, first, last) {
    var best = null;
    for (var ii = 0; ii < ranges.length; ii++) {
      var range = ranges[ii];
      if (range[0] <= line && line <= range[1] &&
          range[0] <= last && range[1] >= first &&
          (!best || range[1] - range[0] < best[1] - best[0])) {
        best = range;
      }
    }
    return best;
  }

  // Links that show the rest of the functions the lines next to a row of
  // hidden lines are in: the one a gap starts in, and the one it ends in.
  // Only functions the diff changes are listed, so the innermost listed
  // one is what encloses a change, if anything does.
  function addScopeLinks(changeset, row, changeset_id, by_side) {
    var sides = [['N', 'new'], ['O', 'old']];
    var hidden = null;
    var ranges = null;
    for (var ii = 0; ii < sides.length && !hidden; ii++) {
      ranges = by_side[sides[ii][1]];
      if (ranges && ranges.length) {
        hidden = getHiddenLines(
          row,
          {changesetID: changeset_id, side: sides[ii][0]});
      }
    }
    if (!hidden) {
      return;
    }

    var last = hidden.first + hidden.len - 1;
    var found = [
      getInnermostRange(ranges, hidden.first - 1, hidden.first, last),
      getInnermostRange(ranges, last + 1, hidden.first, last)
    ];
    var shown = [];
    // Next to core's links, before anything else in their cell.
    var links = JX.DOM.scry(row, 'a', 'show-more');
    var after = links[links.length - 1];
    var insert = function(node) {
      after.parentNode.insertBefore(node, after.nextSibling);
      after = node;
    };
    for (var jj = 0; jj < found.length; jj++) {
      var range = found[jj];
      if (!range || shown.indexOf(range) !== -1) {
        continue;
      }
      shown.push(range);

      var start = Math.max(range[0], hidden.first);
      var end = Math.min(range[1], last);
      if (end < start) {
        continue;
      }

      insert(document.createTextNode(' \u2022 '));
      insert(newScopeLink(
        changeset,
        row,
        range[3],
        hidden.top + '-' + hidden.len + '/' +
          (hidden.top + start - hidden.first) + '-' + (end - start + 1)));
    }
  }

  function newScopeLink(changeset, row, label, range) {
    var link = JX.$N(
      'a',
      {href: '#', className: 'codenav-scope-link'},
      label);
    link.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      // Like core's links: the row is replaced by the lines, and by rows
      // of links for what stays hidden around them.
      JX.DiffChangeset.getForNode(changeset).loadContext(range, row);
    });
    return link;
  }

  // Changesets render lazily, and show more lines in new rows of links.
  var scopeTimer = null;
  new MutationObserver(function() {
    if (scopeTimer === null) {
      scopeTimer = setTimeout(function() {
        scopeTimer = null;
        applyScopeLinks();
      }, 100);
    }
  }).observe(document.body, {childList: true, subtree: true});

  JX.Stratcom.listen('quicksand-redraw', null, function(e) {
    statics.pageID = e.getData().newResponseID;
  });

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
  applyScopeLinks();
});
