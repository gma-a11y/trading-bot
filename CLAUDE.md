Project: Laravel crypto trading bot

Language: PHP (Laravel 12)

Existing system (already working):

- Bitvavo websocket
- realtime trades
- trades → candle builder
- multi-market support
- database persistence
- artisan command: php artisan bot:start

Markets:
BTC-EUR
ETH-EUR
SOL-EUR
XRP-EUR

Intervals:
1m
5m
15m

Goal:
Extend the trading engine with professional price-action analysis.

Important:
Do NOT rewrite working components.
Extend incrementally.

--------------------------------------------------

TARGET FLOW

Current:

websocket
→ trades
→ candle builder
→ database

Target:

websocket
→ trades
→ candle builder
→ in-memory candle cache
→ market structure
→ liquidity detection
→ orderblock detection
→ fair value gaps
→ volume analysis
→ strategy
→ signals
→ database

--------------------------------------------------

PERFORMANCE MODEL

This bot runs continuously.

Avoid repeated database reads.

All analysis must run in memory.

Use:

IN-MEMORY CANDLE CACHE

Maintain rolling cache:

per market
per interval

Store last:

200 candles

Example state:

stateCache[market][interval] = {
candles[],
structure,
liquidityLevels[],
orderBlocks[],
fairValueGaps[],
lastSignal
}

Update cache when candle closes.

Database is used only for persistence.

--------------------------------------------------

MARKET SCANNER ENGINE

Create a scanner loop.

Responsibilities:

update candle cache
detect structure
detect liquidity
detect volume
evaluate strategy

Scanner runs per:

market × interval

Example:

BTC-EUR 1m
BTC-EUR 5m
BTC-EUR 15m

Scanner must only use cached candles.

--------------------------------------------------

PHASE 1 — MARKET STRUCTURE

Detect:

HH (Higher High)
HL (Higher Low)
LH (Lower High)
LL (Lower Low)

Derive:

BOS = Break of Structure
CHOCH = Change of Character

Trend states:

bullish
bearish
neutral

--------------------------------------------------

PHASE 2 — LIQUIDITY

Detect liquidity pools.

Equal highs
Equal lows

If highs/lows cluster in small range → liquidity.

Detect:

LIQUIDITY SWEEP

Example:

price breaks equal highs
then returns below.

--------------------------------------------------

PHASE 3 — ORDERBLOCKS

Detect orderblocks.

Bullish orderblock:

last bearish candle before strong bullish BOS move.

Bearish orderblock:

last bullish candle before strong bearish BOS move.

Store:

price zone
market
interval

--------------------------------------------------

PHASE 4 — FAIR VALUE GAPS

Detect imbalance.

Rule:

candle[n-1].high < candle[n+1].low
or
candle[n-1].low > candle[n+1].high

Store gap zones.

--------------------------------------------------

PHASE 5 — VOLUME

Compute rolling average:

20 candles

Detect volume spike:

currentVolume > 2 × avgVolume

--------------------------------------------------

PHASE 6 — SIGNALS

Bullish signal:

CHOCH or BOS upward
+ liquidity sweep below
+ volume spike
+ retest of orderblock or FVG

Bearish signal:

CHOCH or BOS downward
+ liquidity sweep above
+ volume spike
+ retest of orderblock or FVG

Signal fields:

market
interval
type (BUY / SELL)
price
reason
timestamp

--------------------------------------------------

DATABASE RULES

Reuse existing tables.

Signals table fields:

market
interval
type
price
reason
timestamp

Do not modify schema without asking.

--------------------------------------------------

LOGGING

Keep logs concise.

Examples:

[CANDLE CLOSED]
[STRUCTURE] BOS BTC-EUR
[LIQUIDITY] sweep
[SIGNAL] BUY BTC-EUR

--------------------------------------------------

CODE RULES

Use existing services when possible.

Prefer small services:

CandleCacheService
MarketStructureService
LiquidityService
OrderBlockService
FairValueGapService
VolumeService
StrategyService

Avoid heavy dependencies.

Prefer pure PHP.

Optimize for long-running processes.

--------------------------------------------------

WORKFLOW

1 analyze codebase
2 propose architecture
3 wait for approval
4 implement step-by-step
5 commit after each step

--------------------------------------------------

TOKEN OPTIMIZATION

Minimize explanations.

Focus on code.

Analyze only:

app/Services
app/Models
app/Console
