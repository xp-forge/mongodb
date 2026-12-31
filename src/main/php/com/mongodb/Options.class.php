<?php namespace com\mongodb;

use lang\IllegalArgumentException;

/** @test com.mongodb.unittest.OptionsTest */
class Options {
  protected $pairs;

  /** @param [:var] */
  public function __construct(array $pairs= []) {
    $this->pairs= $pairs;
  }

  /** Build the read preference document for both connections and operations. */
  public static function preference($mode, array $tags= []) {
    $preference= ['mode' => $mode];
    foreach ($tags as $set) {
      if (!is_array($set)) throw new IllegalArgumentException('Expected a tag set');
      if ('primary' === $mode) {
        if ($set) throw new IllegalArgumentException('Cannot use tags with primary');
        continue;
      }

      foreach ($set as $name => $value) {
        if (!is_string($name) || '' === $name || !is_string($value)) {
          throw new IllegalArgumentException('Expected string tag names and values');
        }
      }
      // The empty fallback is a BSON document.
      $preference['tags'][]= $set ?: (object)[];
    }
    return $preference;
  }

  /**
   * Sets read preference
   *
   * @param  string $mode
   * @param  [:string][] $tags Ordered tag sets
   * @return self
   */
  public function readPreference($mode, array $tags= []) {
    $this->pairs['$readPreference']= self::preference($mode, $tags);
    return $this;
  }

  /**
   * Sets read concern (the read isolation level)
   *
   * @see    https://www.mongodb.com/docs/manual/reference/read-concern/
   * @param  string $level
   * @return self
   */
  public function readConcern($level) {
    $this->pairs['readConcern']= ['level' => $level];
    return $this;
  }

  /**
   * Sets write concern (the write acknowledgment)
   *
   * @see    https://www.mongodb.com/docs/manual/reference/write-concern/
   * @param  string|int $w
   * @param  ?int $wtimeout
   * @param  ?bool $journal
   * @return self
   */
  public function writeConcern($w, $wtimeout= null, $journal= null) {
    $this->pairs['writeConcern']= ['w' => $w];
    null === $wtimeout || $this->pairs['writeConcern']['wtimeout']= (int)$wtimeout;
    null === $journal || $this->pairs['writeConcern']['j']= (bool)$journal;
    return $this;
  }

  /**
   * Returns fields to be sent along with the command. Used by Protocol class.
   *
   * @param  com.mongodb.io.Protocol
   * @return [:var]
   */
  public function send($proto) {
    return $this->pairs;
  }
}
