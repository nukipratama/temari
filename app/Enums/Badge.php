<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Single source of truth for run-card badges: slug (backed value) and
 * human-facing label live in one place.
 */
enum Badge: string
{
    case HeatTamer = 'heat_tamer';
    case RainWarrior = 'rain_warrior';
    case EarlyBird = 'early_bird';
    case LongSlowDistance = 'long_slow_distance';
    case NegativeSplit = 'negative_split';
    case HeldBack = 'held_back';
    case NightOwl = 'night_owl';
    case Climber = 'climber';
    case FirstTimer = 'first_timer';
    case Speedster = 'speedster';
    case LongHauler = 'long_hauler';
    case Z2Master = 'z2_master';
    case ColdRunner = 'cold_runner';
    case AllOut = 'all_out';
    case EasyMiles = 'easy_miles';
    case Headwind = 'headwind';

    public function label(): string
    {
        return match ($this) {
            self::HeatTamer => '🔥 Heat Tamer',
            self::RainWarrior => '🌧️ Rain Warrior',
            self::EarlyBird => '🌅 Early Bird',
            self::LongSlowDistance => '🐢 Long Slow Distance',
            self::NegativeSplit => '👻 Negative Split',
            self::HeldBack => '🧘 Held Back',
            self::NightOwl => '🌙 Night Owl',
            self::Climber => '⛰️ Climber',
            self::FirstTimer => '🏅 First Timer',
            self::Speedster => '⚡ Speedster',
            self::LongHauler => '🗺️ Long Hauler',
            self::Z2Master => '🫀 Z2 Master',
            self::ColdRunner => '❄️ Cold Runner',
            self::AllOut => '😤 All Out',
            self::EasyMiles => '☺️ Easy Miles',
            self::Headwind => '🌬️ Headwind',
        };
    }
}
