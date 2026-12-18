<?php


/**
 * "after" is the feed_storydata.id to resume paging from.
 */
class EmailEndpointResponseCursor {
  public int $limit;
  public int $after;

  public function __construct(int $limit, int $after) {
    $this->limit = $limit;
    $this->after = $after;
  }
}
