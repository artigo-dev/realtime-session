<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The objects the store knows without being told: dates and enum cases.
 */
final class BuiltInObjectTest extends StoreTestCase
{
    public function testADateIsStoredAsItsTimeAndTimeZone(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['at'], new \DateTimeImmutable('2026-07-06 12:00:00.123456', new \DateTimeZone('Europe/Vienna')));
        $store->set($id, ['mutable'], new \DateTime('2026-01-31 23:59:59', new \DateTimeZone('UTC')));

        self::assertSame(['__class' => 'DateTimeImmutable', 'time' => '2026-07-06T12:00:00.123456+02:00', 'timezone' => 'Europe/Vienna'], $this->stored($id, 'at'));
        self::assertSame(['__class' => 'DateTime', 'time' => '2026-01-31T23:59:59.000000+00:00', 'timezone' => 'UTC'], $this->stored($id, 'mutable'));
        self::assertSame('Europe/Vienna', $store->get($id, ['at', 'timezone']), 'its fields are addressable');
    }

    /**
     * @return iterable<string, array{\DateTimeInterface}>
     */
    public static function dates(): iterable
    {
        yield 'immutable, a zone by name' => [new \DateTimeImmutable('2026-07-06 12:00:00.123456', new \DateTimeZone('Europe/Vienna'))];
        yield 'immutable, in winter time' => [new \DateTimeImmutable('2026-01-06 12:00:00', new \DateTimeZone('Europe/Vienna'))];
        yield 'mutable' => [new \DateTime('2026-07-06 12:00:00.5', new \DateTimeZone('America/New_York'))];
        yield 'an offset' => [new \DateTimeImmutable('2026-07-06 12:00:00', new \DateTimeZone('+05:30'))];
        yield 'an abbreviation' => [new \DateTimeImmutable('2026-07-06 12:00:00', new \DateTimeZone('CEST'))];
        yield 'UTC' => [new \DateTimeImmutable('2026-07-06 12:00:00.000001', new \DateTimeZone('UTC'))];
        yield 'an offset with seconds' => [new \DateTimeImmutable('1890-06-01 12:00:00', new \DateTimeZone('Europe/Vienna'))];
        yield 'before the year 1' => [new \DateTimeImmutable('-0044-03-15 12:00:00.5', new \DateTimeZone('UTC'))];
        yield 'after the year 9999' => [(new \DateTimeImmutable('9999-12-31 23:00:00', new \DateTimeZone('Europe/Vienna')))->modify('+2 days')];
    }

    #[DataProvider('dates')]
    public function testADateComesBackAsTheSameInstantInTheSameZoneAndClass(\DateTimeInterface $date): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['at'], $date);
        $store->append($id, ['list'], $date);
        $list = $store->get($id, ['list']);
        self::assertIsArray($list);

        foreach ([$store->get($id, ['at']), $list[0] ?? null] as $read) {
            self::assertInstanceOf(\DateTimeInterface::class, $read);
            self::assertSame($date::class, $read::class, 'exactly the one of the two');
            self::assertSame($date->format('U.u'), $read->format('U.u'));
            self::assertSame($date->getTimezone()->getName(), $read->getTimezone()->getName());
            self::assertSame($date->getOffset(), $read->getOffset());
            self::assertSame($date->format(\DATE_RFC3339_EXTENDED.' e'), $read->format(\DATE_RFC3339_EXTENDED.' e'));
        }
    }

    public function testADateWithAnOffsetInSecondsIsWrittenInUtc(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['at'], new \DateTimeImmutable('1890-06-01 12:00:00', new \DateTimeZone('Europe/Vienna')));

        self::assertSame(['__class' => 'DateTimeImmutable', 'time' => '1890-06-01T10:54:39.000000+00:00', 'timezone' => 'Europe/Vienna'], $this->stored($id, 'at'));
    }

    public function testASubclassOfADateIsStoredAsTheDateItExtends(): void
    {
        $store = $this->store();
        $id = self::id();
        $local = new LocalDate('2026-07-06 12:00:00', new \DateTimeZone('Europe/Vienna'));

        $store->set($id, ['at'], $local);

        self::assertSame('DateTimeImmutable', $this->stored($id, 'at', '__class'));
        $read = $store->get($id, ['at']);
        self::assertSame(\DateTimeImmutable::class, \is_object($read) ? $read::class : null);
        self::assertEquals(new \DateTimeImmutable('2026-07-06 12:00:00', new \DateTimeZone('Europe/Vienna')), $read);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function datesThatDoNotRebuild(): iterable
    {
        $date = ['__class' => 'DateTimeImmutable', 'time' => '2026-07-06T12:00:00.000000+02:00', 'timezone' => 'Europe/Vienna'];

        yield 'a time in another form' => [['time' => '2026-07-06 12:00:00'] + $date];
        yield 'a time without microseconds' => [['time' => '2026-07-06T12:00:00+02:00'] + $date];
        yield 'a day that does not exist' => [['time' => '2026-02-31T12:00:00.000000+02:00'] + $date];
        yield 'an hour that does not exist' => [['time' => '2026-07-06T25:00:00.000000+02:00'] + $date];
        yield 'a relative time' => [['time' => 'tomorrow'] + $date];
        yield 'a time that is no text' => [['time' => 1783332000] + $date];
        yield 'an unknown zone' => [['timezone' => 'Mars/Olympus'] + $date];
        yield 'a zone that is no text' => [['timezone' => 2] + $date];
        yield 'no zone' => [['__class' => 'DateTimeImmutable', 'time' => '2026-07-06T12:00:00.000000+02:00']];
        yield 'a field too many' => [$date + ['extra' => 1]];
        yield 'a date class of the application' => [['__class' => LocalDate::class] + $date];
        yield 'the date interface' => [['__class' => 'DateTimeInterface'] + $date];
    }

    /**
     * @param array<mixed> $planted
     */
    #[DataProvider('datesThatDoNotRebuild')]
    public function testADateThatDoesNotRebuildReadsBackAsStored(array $planted): void
    {
        $id = self::id();
        $this->plantDocument($id, json_encode(['at' => $planted], \JSON_THROW_ON_ERROR));

        self::assertSame($planted, $this->store()->get($id, ['at']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function timesOnlyTheTextRefuses(): iterable
    {
        yield 'a month and a day of one digit' => ['2026-7-6T12:00:00.000000+02:00'];
        yield 'a fraction of one digit' => ['2026-07-06T12:00:00.5+02:00'];
        yield 'an offset without a colon' => ['2026-07-06T12:00:00.000000+0200'];
        yield 'Z for the offset' => ['2026-07-06T12:00:00.000000Z'];
        yield 'an offset of hours alone' => ['2026-07-06T12:00:00.000000+02'];
        yield 'a year with a plus' => ['+2026-07-06T12:00:00.000000+02:00'];
    }

    /**
     * Times the parser takes without an error, each of a real instant, in a
     * text the store does not write: only comparing the text with the one
     * the date writes refuses them.
     */
    #[DataProvider('timesOnlyTheTextRefuses')]
    public function testATimeInAFormTheStoreDoesNotWriteReadsBackAsStored(string $time): void
    {
        foreach ([\DateTimeImmutable::class, \DateTime::class] as $class) {
            $parsed = $class::createFromFormat('!x-m-d\TH:i:s.uP', $time);
            self::assertInstanceOf(\DateTimeInterface::class, $parsed, 'the parser takes it');
            self::assertFalse(\DateTimeImmutable::getLastErrors(), 'without a warning');
            self::assertNotSame($time, $parsed->format('x-m-d\TH:i:s.uP'));
        }

        $id = self::id();
        $planted = [
            'immutable' => ['__class' => \DateTimeImmutable::class, 'time' => $time, 'timezone' => 'Europe/Vienna'],
            'mutable' => ['__class' => \DateTime::class, 'time' => $time, 'timezone' => 'Europe/Vienna'],
        ];
        $this->plantDocument($id, json_encode($planted, \JSON_THROW_ON_ERROR));

        self::assertSame($planted, $this->store()->all($id));
    }

    /**
     * @return iterable<string, array{\UnitEnum}>
     */
    public static function cases(): iterable
    {
        yield 'a case without a value' => [Suit::Hearts];
        yield 'a case with a value' => [Size::Large];
    }

    #[DataProvider('cases')]
    public function testAnEnumCaseIsStoredByItsNameAndComesBackAsTheSameCase(\UnitEnum $case): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['case'], $case);
        $store->set($id, ['nested'], ['in' => [$case]]);

        self::assertSame(['__class' => $case::class, 'case' => $case->name], $this->stored($id, 'case'));
        self::assertSame($case, $store->get($id, ['case']));
        self::assertSame(['in' => [$case]], $store->get($id, ['nested']));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function casesThatDoNotRebuild(): iterable
    {
        yield 'a case that does not exist' => [['__class' => Suit::class, 'case' => 'Clubs']];
        yield 'a constant of the enum' => [['__class' => Suit::class, 'case' => 'Trumps']];
        yield 'a value in place of the name' => [['__class' => Size::class, 'case' => 'l']];
        yield 'a name that is no text' => [['__class' => Suit::class, 'case' => 0]];
        yield 'a field too many' => [['__class' => Suit::class, 'case' => 'Hearts', 'value' => 'x']];
        yield 'no name' => [['__class' => Suit::class]];
        yield 'a class that is no enum' => [['__class' => Recorder::class, 'case' => 'Hearts']];
        yield 'an enum no file declares' => [['__class' => 'Artigo\\Session\\Tests\\Store\\NoSuchSuit', 'case' => 'Hearts']];
    }

    /**
     * @param array<mixed> $planted
     */
    #[DataProvider('casesThatDoNotRebuild')]
    public function testACaseThatDoesNotRebuildReadsBackAsStored(array $planted): void
    {
        $id = self::id();
        $this->plantDocument($id, json_encode(['case' => $planted], \JSON_THROW_ON_ERROR));

        self::assertSame($planted, $this->store()->get($id, ['case']));
    }
}
