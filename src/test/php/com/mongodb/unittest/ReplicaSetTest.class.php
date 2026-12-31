<?php namespace com\mongodb\unittest;

use com\mongodb\io\{BSON, Commands, Protocol};
use com\mongodb\{Error, Int64, NoSuitableCandidate, ObjectId, Options, Session, Timestamp};
use lang\IllegalArgumentException;
use peer\ConnectException;
use test\{Assert, Expect, Test, Values};
use util\{Date, UUID};

class ReplicaSetTest {
  use WireTesting;

  /**
   * Returns map of addresses to server kinds
   * 
   * @param  com.mongodb.io.Protocol $proto
   * @return [:?string]
   */
  private function connected($proto) {
    return array_map(
      fn($conn) => $conn->connected() ? $conn->server['$kind'] : null,
      $proto->connections()
    );
  }

  #[Test]
  public function connections_when_first_is_primary() {
    $fixture= $this->protocol([
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1)],
      self::$SECONDARY2 => [$this->hello(self::$SECONDARY2)],
    ]);

    Assert::equals(
      [self::$PRIMARY => TestingConnection::RSPrimary, self::$SECONDARY1 => null, self::$SECONDARY2 => null],
      $this->connected($fixture->connect())
    );
  }

  #[Test]
  public function connections_when_first_is_secondary() {
    $fixture= $this->protocol([
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1)],
      self::$SECONDARY2 => [$this->hello(self::$SECONDARY2)],
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
    ]);

    Assert::equals(
      [self::$SECONDARY1 => TestingConnection::RSSecondary, self::$SECONDARY2 => null, self::$PRIMARY => null],
      $this->connected($fixture->connect())
    );
  }

  #[Test]
  public function connects_to_primary_when_no_secondary_available() {
    $replicaSet= [
      self::$PRIMARY    => [$this->hello(self::$PRIMARY), $this->ok()],
      self::$SECONDARY1 => [],
      self::$SECONDARY2 => [],
    ];
    $fixture= $this->protocol($replicaSet, 'secondaryPreferred')->connect();
    $fixture->read([], [/* anything */]);

    Assert::equals(
      [self::$PRIMARY => TestingConnection::RSPrimary, self::$SECONDARY1 => null, self::$SECONDARY2 => null],
      $this->connected($fixture)
    );
  }

  #[Test, Expect(class: NoSuitableCandidate::class, message: '/No suitable candidate eligible for initial connect/')]
  public function throws_exception_if_none_of_the_nodes_are_reachable() {
    $this->protocol([self::$PRIMARY => null, self::$SECONDARY1 => null, self::$SECONDARY2 => null])->connect();
  }

  #[Test, Expect(class: NoSuitableCandidate::class, message: '/No suitable candidate eligible for initial connect/')]
  public function throws_exception_if_none_of_the_nodes_respond() {
    $this->protocol([self::$PRIMARY => [], self::$SECONDARY1 => [], self::$SECONDARY2 => []])->connect();
  }

  #[Test, Values(['secondary', 'secondaryPreferred'])]
  public function reads_from_first_secondary_with($readPreference) {
    $replicaSet= [
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1), $this->ok()],
      self::$SECONDARY2 => [],
    ];
    $fixture= $this->protocol($replicaSet, $readPreference)->connect();
    $fixture->read([], [/* anything */]);

    Assert::equals(
      [self::$PRIMARY => TestingConnection::RSPrimary, self::$SECONDARY1 => TestingConnection::RSSecondary, self::$SECONDARY2 => null],
      $this->connected($fixture)
    );
  }

  #[Test, Values(['secondary', 'secondaryPreferred'])]
  public function reads_from_first_available_secondary_with($readPreference) {
    $replicaSet= [
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [],
      self::$SECONDARY2 => [$this->hello(self::$SECONDARY2), $this->ok()],
    ];
    $fixture= $this->protocol($replicaSet, $readPreference)->connect();
    $fixture->read([], [/* anything */]);

    Assert::equals(
      [self::$PRIMARY => TestingConnection::RSPrimary, self::$SECONDARY1 => null, self::$SECONDARY2 => TestingConnection::RSSecondary],
      $this->connected($fixture)
    );
  }

  #[Test, Values(['secondary', 'secondaryPreferred'])]
  public function reads_from_any_secondary($readPreference) {
    $replicaSet= [
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1), $this->ok()],
      self::$SECONDARY2 => [$this->hello(self::$SECONDARY2), $this->ok()],
    ];
    $fixture= $this->protocol($replicaSet, $readPreference)->connect();
    $fixture->read([], [/* anything */]);

    $connected= $this->connected($fixture);
    Assert::equals(TestingConnection::RSSecondary, $connected[self::$SECONDARY1] ?? $connected[self::$SECONDARY2]);
  }

  #[Test, Values(['secondary', 'secondaryPreferred'])]
  public function reads_from_another_secondary($readPreference) {
    $replicaSet= [
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [],
      self::$SECONDARY2 => [$this->hello(self::$SECONDARY2), $this->ok()],
    ];
    $fixture= $this->protocol($replicaSet, $readPreference)->connect();
    $fixture->read([], [/* anything */]);

    Assert::equals(
      [self::$PRIMARY => TestingConnection::RSPrimary, self::$SECONDARY1 => null, self::$SECONDARY2 => TestingConnection::RSSecondary],
      $this->connected($fixture)
    );
  }

  #[Test, Values([['primary', 45], ['primaryPreferred', 45], ['secondary', 44], ['secondaryPreferred', 44], ['nearest', 45]])]
  public function reading_with($readPreference, $result) {
    $replicaSet= [
      self::$PRIMARY     => [$this->hello(self::$PRIMARY), $this->cursor([['n' => 45]])],
      self::$SECONDARY1  => [$this->hello(self::$SECONDARY1), $this->cursor([['n' => 44]])],
      self::$SECONDARY2  => [$this->hello(self::$SECONDARY1), $this->cursor([['n' => 44]])],
    ];
    $response= $this->protocol($replicaSet, $readPreference)->connect()->read([], [
      'aggregate' => 'test.entries',
      'pipeline'  => ['$count' => 'n'],
      'cursor'    => (object)[],
      '$db'       => 'test',
    ]);

    Assert::equals([['n' => $result]], $response['body']['cursor']['firstBatch']);
  }

  #[Test]
  public function repeated_tag_sets_in_connection_string() {
    $uri= 'mongodb://localhost?readPreference=secondary&readPreferenceTags=dc:ny,rack:1&readPreferenceTags=dc:ny&readPreferenceTags=';
    $protocol= new Protocol($uri);
    Assert::equals([
      'mode' => 'secondary',
      'tags' => [['dc' => 'ny', 'rack' => '1'], ['dc' => 'ny'], (object)[]]
    ], $protocol->readPreference);
    Assert::equals($uri, $protocol->dsn());
  }

  #[Test, Expect(class: IllegalArgumentException::class), Values(['readPreferenceTags=dc:ny', 'readPreference=secondary&readPreferenceTags=dc'])]
  public function rejects_invalid_tag_sets($query) {
    new Protocol('mongodb://localhost?'.$query);
  }

  #[Test, Expect(class: IllegalArgumentException::class), Values([['primary', [['dc' => 'la']]], ['secondary', ['dc' => 'ny']], ['secondary', [['rack' => 2]]]])]
  public function rejects_invalid_operation_tags($mode, $sets) {
    (new Options())->readPreference($mode, $sets);
  }

  private function tagged($mode= 'secondary', $primary= true) {
    $fixture= $this->protocol([
      self::$PRIMARY    => $primary ? [$this->hello(self::$PRIMARY, ['tags' => ['dc' => 'la']]), $this->ok(['from' => 'primary'])] : [],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1, ['tags' => ['dc' => 'ny', 'rack' => '1']]), $this->ok(['from' => 'first'])],
      self::$SECONDARY2 => [$this->hello(self::$SECONDARY2, ['tags' => ['dc' => 'ny', 'rack' => '2']]), $this->ok(['from' => 'second'])],
    ], $mode)->connect();

    // Prefer the first secondary when the tag sets do not distinguish between them.
    $fixture->nodes['secondary']= [self::$SECONDARY1, self::$SECONDARY2];
    return $fixture;
  }

  private function preferences() {
    yield ['secondary', [['rack' => '2'], ['dc' => 'ny']], 'second'];
    yield ['secondary', [['dc' => 'ny', 'rack' => '2']], 'second'];
    yield ['secondary', [['dc' => 'sf'], []], 'first'];
    yield ['secondaryPreferred', [['dc' => 'sf']], 'primary'];
    yield ['secondaryPreferred', [['dc' => 'sf'], ['rack' => '2']], 'second'];
    yield ['primaryPreferred', [['dc' => 'ny']], 'primary'];
    yield ['nearest', [['dc' => 'ny', 'rack' => '2']], 'second'];
    yield ['nearest', [['dc' => 'la']], 'primary'];
  }

  #[Test, Values(from: 'preferences')]
  public function reads_from_the_best_matching_member($mode, $sets, $expected) {
    $fixture= $this->tagged($mode);
    $fixture->readPreference['tags']= $sets;
    Assert::equals($expected, $fixture->read([], ['find' => 'test'])['body']['from']);
  }

  #[Test]
  public function primary_preferred_filters_secondaries_when_primary_is_down() {
    $fixture= $this->tagged('primaryPreferred', false);
    $fixture->readPreference['tags']= [['rack' => '2']];
    Assert::equals('second', $fixture->read([], ['find' => 'test'])['body']['from']);
  }

  #[Test, Expect(class: NoSuitableCandidate::class), Values(['secondary', 'nearest'])]
  public function fails_without_a_matching_member($mode) {
    $fixture= $this->tagged($mode);
    $fixture->readPreference['tags']= [['dc' => 'ny', 'rack' => '3']];
    $fixture->read([], ['find' => 'test']);
  }

  #[Test]
  public function command_uses_operation_tags_before_pinning_the_connection() {
    $fixture= $this->tagged('primary');
    $commands= Commands::reading($fixture);
    Assert::equals($fixture->connections()[self::$PRIMARY], $commands->connection());
    $options= (new Options())->readPreference('secondary', [['rack' => '2']]);
    Assert::equals('second', $commands->send([$options], ['find' => 'test'])['body']['from']);
    Assert::equals($fixture->connections()[self::$SECONDARY2], $commands->connection());
  }

  #[Test]
  public function secondary_fallback_skips_unconfigured_members() {
    $fixture= $this->protocol([
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1, ['tags' => (object)[]]), $this->ok(['from' => 'first'])],
    ], 'secondary')->connect();
    $fixture->readPreference['tags']= [['dc' => 'unknown'], []];
    Assert::equals('first', $fixture->read([], ['find' => 'test'])['body']['from']);
  }

  #[Test]
  public function router_receives_tag_sets_without_local_filtering() {
    $hello= ['documents' => [['ok' => 1, 'msg' => 'isdbgrid']]];
    $fixture= $this->protocol([$hello, $this->ok()])->connect();
    $options= (new Options())->readPreference('secondary', [['dc' => 'la'], []]);
    $commands= Commands::reading($fixture);
    $commands->send([$options], ['find' => 'test']);
    $bson= new BSON();
    $offset= 0;
    $sent= $bson->document($bson->sections($commands->connection()->command(-1)), $offset);
    Assert::equals(
      ['mode' => 'secondary', 'tags' => [['dc' => 'la'], (object)[]]],
      $sent['$readPreference']
    );
  }

  #[Test]
  public function retries_tagged_read_on_a_reachable_router() {
    $hello= ['documents' => [['ok' => 1, 'msg' => 'isdbgrid']]];
    $fixture= $this->protocol([
      'a.test:27017' => null,
      'b.test:27017' => [$hello, null, $hello, $this->ok(['from' => 'router'])],
    ])->connect();
    $options= (new Options())->readPreference('secondary', [['dc' => 'la']]);
    Assert::equals('router', $fixture->read([$options], ['find' => 'test'])['body']['from']);
    Assert::equals([['dc' => 'la']], $fixture->connections()['b.test:27017']->command(-1)['$readPreference']['tags']);
  }

  #[Test, Values([true, false])]
  public function standalone_ignores_tag_sets($command) {
    $fixture= $this->protocol([['documents' => [['ok' => 1]]], $this->ok()])->connect();
    $options= (new Options())->readPreference('secondary', [['dc' => 'ny']]);
    if ($command) {
      Commands::reading($fixture)->send([$options], ['find' => 'test']);
    } else {
      $fixture->read([$options], ['find' => 'test']);
    }
    Assert::equals(['find' => 'test'], $fixture->connections()[self::$PRIMARY]->command(-1));
  }

  #[Test]
  public function reads_from_tagged_secondary_during_election() {
    $fixture= $this->protocol([
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1, ['primary' => null]), $this->ok(['from' => 'first'])],
    ])->connect();
    $options= (new Options())->readPreference('secondary', [['provider' => 'AWS']]);
    Assert::equals('first', $fixture->read([$options], ['find' => 'test'])['body']['from']);
    Assert::equals([], $fixture->candidates(['mode' => 'primary']));
  }

  #[Test, Values([[10, 2, 'second'], [1, 3, 'first']])]
  public function nearest_uses_round_trip_time_within_the_first_matching_set($first, $second, $expected) {
    $fixture= $this->tagged('nearest');
    foreach ([self::$PRIMARY => 0.5, self::$SECONDARY1 => $first, self::$SECONDARY2 => $second] as $node => $ms) {
      $fixture->establish([$node], 'connect')->roundTripTime= $ms;
    }
    $options= (new Options())->readPreference('nearest', [['dc' => 'ny'], []]);
    Assert::equals($expected, $fixture->read([$options], ['find' => 'test'])['body']['from']);
  }

  #[Test]
  public function retry_and_get_more_use_the_operation_preference() {
    $hello= $this->hello(self::$SECONDARY1, ['tags' => ['dc' => 'ny']]);
    $fixture= $this->protocol([
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [$hello, null, $hello, $this->ok(), $this->ok()],
    ]);
    $options= (new Options())->readPreference('secondary', [['dc' => 'ny']]);
    $commands= Commands::reading($fixture);
    $commands->send([$options], ['find' => 'entries']);
    $commands->send([], ['getMore' => new Int64(1)]);
    $conn= $fixture->connections()[self::$SECONDARY1];
    Assert::equals('entries', $conn->command(-2)['find']);
    Assert::equals($conn->command(-2)['$readPreference'], $conn->command(-1)['$readPreference']);
  }

  #[Test, Values([true, false])]
  public function reads_from_a_demoted_primary_using_its_new_tags($command) {
    $demoted= $this->hello(self::$PRIMARY, [
      'isWritablePrimary' => false, 'secondary' => true, 'primary' => self::$SECONDARY1, 'tags' => ['dc' => 'ny']
    ]);
    $fixture= $this->protocol([
      self::$PRIMARY    => [$this->hello(self::$PRIMARY), $this->error(10107, 'NotWritablePrimary'), $demoted, $this->ok(['from' => 'old'])],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1), $this->ok(), $this->ok(['from' => 'new'])],
    ], 'secondary')->connect();
    $fixture->establish([self::$SECONDARY1], 'connect');
    $fixture->readPreference['tags']= [['dc' => 'ny']];
    if ($command) {
      Commands::writing($fixture)->send([], ['insert' => 'test']);
    } else {
      $fixture->write([], ['insert' => 'test']);
    }
    Assert::equals('old', $fixture->read([], ['find' => 'test'])['body']['from']);
    Assert::equals(['mode' => 'primary'], $fixture->connections()[self::$SECONDARY1]->command(-1)['$readPreference']);
    $options= (new Options())->readPreference('primaryPreferred', [['dc' => 'ny']]);
    Assert::equals('new', $fixture->read([$options], ['find' => 'test'])['body']['from']);
  }

  #[Test]
  public function writing() {
    $replicaSet= [
      self::$PRIMARY     => [$this->hello(self::$PRIMARY), [
        'flags' => 0,
        'body'  => [
          'n'          => 1,
          'electionId' => new ObjectId('7fffffff0000000000000136'),
          'opTime'     => ['ts' => new Timestamp(1647691293, 15), 't' => new Int64(310)],
          'ok'         => 1
        ]
      ]],
      self::$SECONDARY1  => [$this->hello(self::$SECONDARY1), [
        'flags' => 0,
        'body'  => [
          'topologyVersion' => ['processId' => new ObjectId('6235b49ff525c94b4ecdd835'), 'counter' => new Int64(4)],
          'ok'              => 0,
          'errmsg'          => 'not master',
          'code'            => 10107,
          'codeName'        => 'NotWritablePrimary',
        ]
      ]],
      self::$SECONDARY2  => [],
    ];
    $response= $this->protocol($replicaSet)->connect()->write([], [
      'delete'    => 'test',
      'deletes'   => [['q' => ['_id' => new ObjectId('622b53218e7205b37f8f8774')], 'limit' => 1]],
      'ordered'   => true,
      '$db'       => 'test',
    ]);

    Assert::equals(1, $response['body']['n']);
  }

  #[Test, Expect(class: NoSuitableCandidate::class, message: '/No suitable candidate eligible for reading with secondary/')]
  public function read_throws_if_no_secondaries_are_available() {
    $replicaSet= [
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [],
      self::$SECONDARY2 => [],
    ];
    $fixture= $this->protocol($replicaSet, 'secondary')->connect();
    $fixture->read([], [/* anything */]);
  }

  #[Test, Expect(class: NoSuitableCandidate::class, message: '/No suitable candidate eligible for writing/')]
  public function write_throws_if_no_primary_is_available() {
    $replicaSet= [
      self::$PRIMARY    => [],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1)],
      self::$SECONDARY2 => [$this->hello(self::$SECONDARY2)],
    ];
    $fixture= $this->protocol($replicaSet, 'primary')->connect();
    $fixture->write([], [/* anything */]);
  }

  #[Test]
  public function reconnects_when_checking_for_socket_with_ping_fails() {
    $replicaSet= [
      self::$PRIMARY    => [$this->hello(self::$PRIMARY)],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1), $this->cursor([['n' => 44]]), null, $this->hello(self::$SECONDARY1), $this->cursor([['n' => 45]])],
      self::$SECONDARY2 => [],
    ];
    $fixture= $this->protocol($replicaSet, 'secondary')->connect();
    $fixture->socketCheckInterval= 0;

    // This will connect and then read from secondary #1 successfully.
    $fixture->read([], [
      'aggregate' => 'test.entries',
      'pipeline'  => ['$count' => 'n'],
      'cursor'    => (object)[],
      '$db'       => 'test',
    ]);

    // This will first run into an error while pinging secondary #1, closing the
    // connection, subsequently reconnecting and then fetching the new count.
    $response= $fixture->read([], [
      'aggregate' => 'test.entries',
      'pipeline'  => ['$count' => 'n'],
      'cursor'    => (object)[],
      '$db'       => 'test',
    ]);

    Assert::equals([['n' => 45]], $response['body']['cursor']['firstBatch']);
  }

  #[Test]
  public function does_not_disconnect_for_operation_errors() {
    $replicaSet= [
      self::$PRIMARY    => [$this->hello(self::$PRIMARY), [
        'flags' => 0,
        'body'  => [
          'topologyVersion' => ['processId' => new ObjectId('6235b49ff525c94b4ecdd835'), 'counter' => new Int64(4)],
          'ok'              => 0,
          'errmsg'          => 'Unallowed argument in listDatabases command: filter',
          'code'            => 8000,
          'codeName'        => 'AtlasError',
        ]
      ]],
      self::$SECONDARY1 => [$this->hello(self::$SECONDARY1)],
      self::$SECONDARY2 => [$this->hello(self::$SECONDARY2)],
    ];
    $fixture= $this->protocol($replicaSet, 'primary')->connect();

    Assert::throws(Error::class, fn() => $fixture->read([], [/* anything */]));
    Assert::equals(
      [self::$PRIMARY => TestingConnection::RSPrimary, self::$SECONDARY1 => null, self::$SECONDARY2 => null],
      $this->connected($fixture)
    );
  }

  #[Test]
  public function reconnect_using_nearest_when_disconnected() {
    $replicaSet= [
      self::$PRIMARY     => [$this->hello(self::$PRIMARY), $this->hello(self::$PRIMARY), $this->cursor([['n' => 45]])],
      self::$SECONDARY1  => [$this->hello(self::$SECONDARY1)],
      self::$SECONDARY2  => [$this->hello(self::$SECONDARY2)],
    ];
    $protocol= $this->protocol($replicaSet, 'nearest')->connect();

    // Simulate all connections are closed
    foreach ($protocol->connections() as $connection) {
      $connection->close();
    }

    // Calling read() will reconnect
    $response= $protocol->read([], [
      'aggregate' => 'test.entries',
      'pipeline'  => ['$count' => 'n'],
      'cursor'    => (object)[],
      '$db'       => 'test',
    ]);
    Assert::equals([['n' => 45]], $response['body']['cursor']['firstBatch']);
  }
}
