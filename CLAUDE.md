# Trading Bot — Claude Code Instructions

## Omgeving
- Laravel 12, PHP 8.3, MySQL 8, NodeJS 22
- Filament admin dashboard
- Ubuntu 24.04 VPS via Coolify

## Database credentials
DB_CONNECTION=mysql
DB_HOST=kok4gwo44sk0ok4o80osk8og
DB_PORT=3306
DB_DATABASE=trading
DB_USERNAME=trading
DB_PASSWORD=yFPCOZolj7h15wxVfTVNONCEKe5s8uT600Bm4nSJNZQHuq6hOKsDSGs00KVU9Uct

## Projectstructuur
app/Console/Commands/StartTradingBot.php
app/Services/BitvavoService.php
app/Services/BitvavoWebsocketService.php
app/Services/MarketScannerService.php
app/Services/PriceActionService.php
app/Services/StrategyService.php
app/Services/TradeExecutorService.php

## Database tabellen
- markets (symbol, name, status)
- candles (market, interval, open, high, low, close, volume, timestamp)
- signals (market, type, price, reason, timestamp)
- trades (market, side, amount, price, status, timestamp)
- positions (market, side, amount, entry_price, current_price, pnl, status)

## Flow
websocket → market scanner → price action → strategie → trade executor → database

## Prioriteit
1. stabiele websocket verbinding (Bitvavo wss://ws.bitvavo.com/v2/)
2. candles bouwen uit trades
3. trend detectie HH/HL
4. signal generatie
5. signals opslaan in database

## Strategie
- Trend gebaseerd: Higher Highs / Higher Lows
- Level retests
- Compressie detectie

## Regels
- Werk stap voor stap
- Modulaire architectuur
- Stel alleen vragen bij architectuur/strategie keuzes
- Gebruik redelijke standaard aannames
- Korte antwoorden, focus op implementatie
