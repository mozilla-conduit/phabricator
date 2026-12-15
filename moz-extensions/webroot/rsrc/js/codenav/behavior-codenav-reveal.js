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
// it, from the analysis of the diff. And while scrolling through a file,
// it keeps the first lines of the blocks around the line at the top of the
// screen in sight, below the banner with the file's name.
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
    statics.resetStructureQueue();
    statics.seekHash();
    statics.applyScopeLinks();
    statics.updateSticky();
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

  // Changeset ID => what the analysis knows about its structure, or null
  // while it loads or if it can't be:
  //   - "scopes": functions and classes the diff changes, by side, as
  //     [line, endLine, kind, label] (see CodeNavScopeRanges);
  //   - "headers": first lines of blocks, by side, as [line, endLine,
  //     text] (see CodeNavBlockHeaders).
  var structures = {};

  // Rows of "Show more" links already given links of their own.
  var linkedRows = new WeakSet();

  // Changesets are asked for in batches of the page's diff, one request
  // after another, so a revision with many files makes few requests:
  // the IDs still to ask for, in page order, and whether a request is out.
  // Each page's queue is its own: one request is for one diff.
  var structureQueue = [];
  var structureLoading = false;
  var structureBatchSize = 50;
  // How many times a request failed, or found the diff not analyzed yet,
  // e.g. right after it was uploaded. The diff is analyzed as a whole, so
  // this counts for all of its changesets.
  var structureAttempts = 0;
  var maxStructureAttempts = 8;
  // Which page the queue is for: answers for another page are dropped.
  var structureGeneration = 0;

  function resetStructureQueue() {
    for (var ii = 0; ii < structureQueue.length; ii++) {
      delete structures[structureQueue[ii]];
    }
    structureQueue = [];
    structureLoading = false;
    structureAttempts = 0;
    structureGeneration++;
  }
  statics.resetStructureQueue = resetStructureQueue;

  function queueStructure(changeset_id) {
    structures[changeset_id] = null;
    structureQueue.push(changeset_id);
  }

  function loadStructures(page_config) {
    if (structureLoading || !structureQueue.length) {
      return;
    }
    structureLoading = true;
    var batch = structureQueue.splice(0, structureBatchSize);
    var generation = structureGeneration;

    // Asked for again later, less and less often: the diff view is
    // complete without it meanwhile. Batches after it wait.
    var retry = function() {
      if (generation !== structureGeneration) {
        return;
      }
      structureAttempts++;
      if (structureAttempts >= maxStructureAttempts) {
        return;
      }
      setTimeout(function() {
        if (generation !== structureGeneration) {
          return;
        }
        structureQueue = batch.concat(structureQueue);
        structureLoading = false;
        loadStructures(page_config);
      }, 5000 * Math.pow(2, structureAttempts - 1));
    };

    var request = new JX.Request(page_config.scopesURI, function(response) {
      if (generation !== structureGeneration) {
        return;
      }
      if (response.pending) {
        retry();
        return;
      }
      var found = response.changesets || {};
      for (var ii = 0; ii < batch.length; ii++) {
        var result = found[batch[ii]] || {};
        structures[batch[ii]] = {
          scopes: result.scopes || {},
          headers: result.headers || {}
        };
      }
      structureLoading = false;
      applyScopeLinks();
      updateSticky();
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
      if (!structures.hasOwnProperty(changeset_id)) {
        queueStructure(changeset_id);
      }
      // Not rendered yet.
      if (!changeset.querySelector('table.differential-diff')) {
        continue;
      }
      var structure = structures[changeset_id];
      if (!structure) {
        continue;
      }

      var rows = JX.DOM.scry(changeset, 'tr', 'context-target');
      var waiting = [];
      for (var hh = 0; hh < rows.length; hh++) {
        updateContextHeaders(rows[hh], changeset_id, structure.headers);
      }
      for (var jj = 0; jj < rows.length; jj++) {
        if (!linkedRows.has(rows[jj]) &&
            JX.DOM.scry(rows[jj], 'a', 'show-more').length) {
          waiting.push(rows[jj]);
        }
      }
      for (var kk = 0; kk < waiting.length; kk++) {
        linkedRows.add(waiting[kk]);
        addScopeLinks(changeset, waiting[kk], changeset_id, structure.scopes);
      }
    }
    loadStructures(page_config);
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

  // Row of hidden lines => the header lines shown in it, so it's only
  // changed when they change.
  var contextKeys = new WeakMap();

  // In a row of hidden lines, the first lines of the blocks the line after
  // them is in: that line is what is read next, out of its context. Core
  // shows one line there, guessed from indentation, in the side-by-side
  // view only: this takes its place, or goes below the links.
  //
  // Blocks whose first line is shown already, above, are left out, so
  // showing one, e.g. by clicking it, leaves the blocks still hidden.
  function updateContextHeaders(row, changeset_id, by_side) {
    var side = (by_side['new'] && by_side['new'].length) ? 'new' : 'old';
    var headers = by_side[side];
    if (!headers || !headers.length) {
      return;
    }
    var target = {
      changesetID: changeset_id,
      side: (side === 'new' ? 'N' : 'O')
    };
    var hidden = getHiddenLines(row, target);
    if (!hidden) {
      return;
    }
    var line = hidden.first + hidden.len;
    var shown = getHeadersFor(
      headers,
      line,
      function(header) {
        return !document.getElementById(
          'C' + changeset_id + target.side + 'L' + header[0]);
      });

    var key = shown.map(function(header) { return header[0]; }).join(',');
    if (contextKeys.get(row) === key) {
      return;
    }
    // Core's guess is only replaced, never brought back. It's kept where
    // the line isn't in any block the analysis knows, which may be for
    // lack of the lines around it, but not where all of its blocks are
    // shown: it would repeat a line above.
    if (!contextKeys.has(row) && !getHeadersFor(headers, line).length) {
      return;
    }
    contextKeys.set(row, key);

    var number_cell = row.querySelector(
      'td.show-context-line:not(.left-context)');
    var text_cell = row.querySelector('td.show-context');
    var ii;
    if (number_cell && text_cell) {
      var numbers = [];
      var texts = [];
      for (ii = 0; ii < shown.length; ii++) {
        numbers.push(
          JX.$N('div', {className: 'codenav-context-number'},
            String(shown[ii][0])));
        texts.push(newHeaderLink(
          changeset_id,
          target,
          shown[ii][0],
          'codenav-context-text',
          shown[ii][2]));
      }
      number_cell.removeAttribute('data-n');
      JX.DOM.setContent(number_cell, numbers);
      JX.DOM.setContent(text_cell, texts);
      return;
    }

    var cell = row.querySelector('td.show-more');
    var old = cell.querySelector('.codenav-context');
    if (old) {
      JX.DOM.remove(old);
    }
    if (!shown.length) {
      return;
    }
    var lines = [];
    for (ii = 0; ii < shown.length; ii++) {
      lines.push(newHeaderLink(
        changeset_id,
        target,
        shown[ii][0],
        'codenav-context-line',
        [
          JX.$N('span', {className: 'codenav-context-number'},
            String(shown[ii][0])),
          JX.$N('span', {className: 'codenav-context-text'}, shown[ii][2])
        ]));
    }
    var block = JX.$N('div', {className: 'codenav-context'}, lines);
    var code = row.parentNode.querySelector('td[data-copy-mode]');
    if (code) {
      block.style.font = window.getComputedStyle(code).font;
    }
    cell.appendChild(block);
  }

  // A link to a line that shows it, loading it if it's hidden, like links
  // in popovers.
  function newHeaderLink(changeset_id, target, line, class_name, content) {
    var href = '#C' + changeset_id + target.side + 'L' + line;
    var link = JX.$N('a', {href: href, className: class_name}, content);
    link.addEventListener('click', function(e) {
      // Opening the line in a new tab or window is left to the browser.
      if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey ||
          e.altKey) {
        return;
      }
      e.preventDefault();
      e.stopPropagation();
      if (window.history && window.history.replaceState) {
        window.history.replaceState(window.history.state, '', href);
      }
      seek(parseAnchor(href));
    });
    return link;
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

  // -- Block headers ------------------------------------------------------

  // At most this many headers are shown, the innermost ones: deep nesting
  // would otherwise cover the code.
  var maxHeaders = 5;

  var stickyNode = null;
  var stickyKey = null;
  // How high one header is, once some were shown.
  var stickyLineHeight = 0;
  var stickyFrame = null;

  function getStickyNode() {
    if (!stickyNode) {
      stickyNode = JX.$N('div', {className: 'codenav-sticky'});
      stickyNode.setAttribute('aria-hidden', 'true');
    }
    return stickyNode;
  }

  function hideSticky() {
    stickyKey = null;
    if (stickyNode && stickyNode.parentNode) {
      JX.DOM.remove(stickyNode);
    }
  }

  // Where the sticky headers go: below core's banner with the file's
  // name, if it is shown.
  function getStickyTop() {
    var banner = document.getElementById('diff-banner');
    if (banner && banner.parentNode) {
      return Math.max(0, banner.getBoundingClientRect().bottom);
    }
    return 0;
  }

  // The rendered changeset of the page's diff whose table spans a height
  // of the viewport, with its ID and table.
  function getChangesetAt(y) {
    var changesets = JX.DOM.scry(
      document.body,
      'div',
      'differential-changeset');
    for (var ii = 0; ii < changesets.length; ii++) {
      var data = JX.Stratcom.getData(changesets[ii]);
      if (!data.right || data.left !== data.right) {
        continue;
      }
      var table = changesets[ii].querySelector('table.differential-diff');
      if (!table) {
        continue;
      }
      var rect = table.getBoundingClientRect();
      if (rect.top <= y && y < rect.bottom) {
        return {id: String(data.right), table: table, rect: rect};
      }
    }
    return null;
  }

  // The row of a table at a height of the viewport, by binary search: a
  // file can have thousands of rows. Hidden rows have no height and no
  // place, so a probe falls on the next row that is shown.
  function getRowAt(table, y) {
    var rows = table.rows;
    var lo = 0;
    var hi = rows.length - 1;
    while (lo <= hi) {
      var mid = Math.floor((lo + hi) / 2);
      var probe = mid;
      var rect = rows[probe].getBoundingClientRect();
      while (!rect.height && probe < hi) {
        probe++;
        rect = rows[probe].getBoundingClientRect();
      }
      if (!rect.height) {
        // Nothing is shown from "mid" on.
        hi = mid - 1;
        continue;
      }
      mid = probe;
      if (y < rect.top) {
        hi = mid - 1;
      } else if (y >= rect.bottom) {
        lo = mid + 1;
      } else {
        return mid;
      }
    }
    return null;
  }

  // The line a row of a table is on, on a side: rows of the other side
  // count as the line before them. A row of hidden lines counts as the line
  // after it, which is what is read next: on a short page, it may be all
  // there is below the banner.
  function getLineAtRow(table, index, target) {
    var rows = table.rows;
    var is_hidden = JX.Stratcom.hasSigil(rows[index], 'context-target');
    var steps = is_hidden ? [1, -1] : [-1, 1];
    for (var ii = 0; ii < steps.length; ii++) {
      for (var jj = index; jj >= 0 && jj < rows.length; jj += steps[ii]) {
        var line = getRowLine(rows[jj], target);
        if (line !== null) {
          return {line: line, row: rows[jj]};
        }
      }
    }
    return null;
  }

  // The side a row of a table shows, as a target: the old one for rows of
  // removed lines only, so the headers of a removed block are those of the
  // block, otherwise the new one. Rows without lines, e.g. of inline
  // comments, show the side of the row above them. A side without headers
  // isn't used.
  function getTargetAtRow(table, index, changeset_id, structure) {
    var side = 'N';
    var rows = table.rows;
    var old_target = {changesetID: changeset_id, side: 'O'};
    var new_target = {changesetID: changeset_id, side: 'N'};
    for (var ii = index; ii >= 0; ii--) {
      if (JX.Stratcom.hasSigil(rows[ii], 'context-target') ||
          getRowLine(rows[ii], new_target) !== null) {
        break;
      }
      if (getRowLine(rows[ii], old_target) !== null) {
        side = 'O';
        break;
      }
    }
    var headers = structure.headers[side === 'N' ? 'new' : 'old'];
    if (!headers || !headers.length) {
      side = (side === 'N') ? 'O' : 'N';
    }
    return {changesetID: changeset_id, side: side};
  }

  // The headers of the blocks a line is in, outermost first, without those
  // whose header is the line itself, and those a filter rejects.
  function getHeadersFor(headers, line, filter) {
    var out = [];
    for (var ii = 0; ii < headers.length; ii++) {
      var header = headers[ii];
      if (header[0] >= line) {
        break;
      }
      if (line <= header[1] && (!filter || filter(header))) {
        out.push(header);
      }
    }
    return out.slice(Math.max(0, out.length - maxHeaders));
  }

  function updateSticky() {
    stickyFrame = null;
    var page_config = getConfig();
    if (!page_config || !page_config.scopesURI) {
      hideSticky();
      return;
    }

    var top = getStickyTop();
    var found = getChangesetAt(top + 1);
    var structure = found && structures[found.id];
    if (!structure) {
      hideSticky();
      return;
    }

    // The headers are those of the first line fully below them, which
    // depends on how many there are: look again below each guess, until
    // the number settles. A line the headers cover even in part is
    // scrolled past, so its own header is among them: otherwise a
    // function's first line could hide below the headers of its blocks.
    var shown = [];
    var at = null;
    var target = null;
    var height = 0;
    for (var pass = 0; pass < 4; pass++) {
      var bottom = top + height;
      var index = getRowAt(found.table, bottom + 1);
      if (index !== null) {
        target = getTargetAtRow(found.table, index, found.id, structure);
        at = getLineAtRow(found.table, index, target);
      } else {
        at = null;
      }
      if (!at) {
        hideSticky();
        return;
      }
      var rect = at.row.getBoundingClientRect();
      var line = (rect.top < bottom - 1) ? at.line + 1 : at.line;
      shown = getHeadersFor(
        structure.headers[target.side === 'N' ? 'new' : 'old'] || [],
        line);
      if (!shown.length) {
        hideSticky();
        return;
      }
      // Rows of long lines wrap: one header is as high as one line.
      var next = shown.length * (stickyLineHeight || rect.height);
      if (next === height) {
        break;
      }
      height = next;
    }

    renderSticky(found, target, shown, at.row, top);
  }
  statics.updateSticky = updateSticky;

  function renderSticky(found, target, shown, row, top) {
    var node = getStickyNode();

    // Over the side the headers are from: the cell with its line numbers
    // and what follows.
    var number = row.querySelector(
      '[id^="C' + found.id + target.side + 'L"]');
    var code = number ? number.nextElementSibling : null;
    while (code && (code.nodeName !== 'TD' ||
        code.classList.contains('copy'))) {
      code = code.nextElementSibling;
    }
    if (!number || !code) {
      hideSticky();
      return;
    }
    var left = number.getBoundingClientRect().left;
    var right = found.rect.right;

    node.style.top = top + 'px';
    node.style.left = left + 'px';
    node.style.width = (right - left) + 'px';
    node.style.font = window.getComputedStyle(code).font;

    var key = found.id + ':' + target.side + ':' +
      shown.map(function(header) { return header[0]; }).join(',');
    if (key !== stickyKey) {
      stickyKey = key;
      var number_width = number.getBoundingClientRect().width;
      var lines = [];
      for (var ii = 0; ii < shown.length; ii++) {
        lines.push(newStickyLine(found.id, target, shown[ii], number_width));
      }
      JX.DOM.setContent(node, lines);
    }

    if (!node.parentNode) {
      document.body.appendChild(node);
    }
    if (node.firstChild) {
      stickyLineHeight = node.firstChild.getBoundingClientRect().height;
    }
  }

  function newStickyLine(changeset_id, target, header, number_width) {
    var number = JX.$N(
      'span',
      {className: 'codenav-sticky-number'},
      String(header[0]));
    number.style.width = number_width + 'px';

    var link = newHeaderLink(
      changeset_id,
      target,
      header[0],
      'codenav-sticky-line',
      [number, JX.$N('span', {className: 'codenav-sticky-text'}, header[2])]);
    // The headers repeat lines of the diff, and are hidden from screen
    // readers: nothing in them can be focused either.
    link.setAttribute('tabindex', '-1');
    return link;
  }

  function isOwnMutation(record) {
    if (stickyNode.contains(record.target)) {
      return true;
    }
    var nodes = [].concat(
      Array.prototype.slice.call(record.addedNodes),
      Array.prototype.slice.call(record.removedNodes));
    for (var ii = 0; ii < nodes.length; ii++) {
      if (nodes[ii] !== stickyNode) {
        return false;
      }
    }
    return true;
  }

  function scheduleSticky() {
    if (stickyFrame === null) {
      stickyFrame = window.requestAnimationFrame(updateSticky);
    }
  }
  window.addEventListener('scroll', scheduleSticky, {passive: true});
  window.addEventListener('resize', scheduleSticky);

  // Changesets render lazily, and show more lines in new rows of links.
  var scopeTimer = null;
  new MutationObserver(function(records) {
    // The sticky headers changing, or being shown or hidden, is no reason
    // to look again.
    var is_own = !!stickyNode;
    for (var ii = 0; ii < records.length && is_own; ii++) {
      is_own = isOwnMutation(records[ii]);
    }
    if (is_own) {
      return;
    }
    if (scopeTimer === null) {
      scopeTimer = setTimeout(function() {
        scopeTimer = null;
        applyScopeLinks();
        updateSticky();
      }, 100);
    }
  }).observe(document.body, {childList: true, subtree: true});

  JX.Stratcom.listen('quicksand-redraw', null, function(e) {
    statics.pageID = e.getData().newResponseID;
    hideSticky();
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
  updateSticky();
});
