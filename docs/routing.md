# Routing

The signal paths of the rigs this repository measured with: Krampustek as it was built, the inside of the 8x8, and
the earlier rigs. The cables with every socket are on [Wiring](wiring.html), the filters, delays and limiters on
[Settings](stack.html).

## Krampustek

### Krampustek 2026-12-19

Krampustek ran on 2026-12-19 together with PSL and Innschleife, indoors at Gasthof Gut Staudham near Wasserburg.
SdWa5, PSL, Innschleife and Sepp each have a frame. SdWa5's part is drawn as built; for the parts of the others,
"planned" and "not recorded" say what nobody noted on site.

- **Booth:** the Pioneer XDJ-RR of SdWa5 played into an Allen & Heath Xone:92. From there the signal took two paths
  (owner, 2026-12-22): to PSL, who distributed it, and from the booth out to Sepp's Behringer EP4000 Europower with
  his two 15-inch 2-way boxes. Which other sources played is not recorded. Two L, R pairs as 4 × XLR over a CAT core
  were planned for the path to PSL.
- **PSL:** a Soundcraft mixer behind at the amplifiers was planned as stagebox and only DSP, controlled wirelessly
  from a computer of PSL, and feeding the 8x8 of SdWa5, PSL's DSP amplifiers and the Innschleife DSP (PSL,
  2026-12-09). PSL measured its own system with a mic of its own; a MOTU M2 was planned for it. The amplifier and mic
  models are not recorded.
- **Tops of SdWa5:** DCX Out1 and Out2 are named Left and were heard on the top standing right, so the DCX sources were
  swapped: Out1 and Out2 took input B, Out3 and Out4 input A. Where the sides crossed is not recorded, so this page
  and [Wiring](wiring.html#dcx) draw the tops as cabled to plan.
- **Centre top:** Tecnare 3 hung on DCX Out5 and Out6 through the GISEN M60D, fed from the sum of both inputs. It was
  muted, because its horn way played nothing ([Krampustek measurements](krampustek-sessions.html#centre-top)).
- **Amplifiers:** the gain knobs of every amplifier stood fully up (owner, 2026-12-22). The gains are those of the
  hall: 26 dB on the TIP10000q, and 32 dB on the MM14K, read on #1 and #4 only. The gain of the M60D is not recorded.
- **Mics:** M1 to M3 stood on the stands P1 to P3 ([Krampustek rig](krampustek-rig.html#mic-key)).

The VIM3 did not control the Soundcraft. The PSL and Innschleife cabinets are those of the event file
[`events/next-event-light.yaml`](https://github.com/SdWa5/3d/blob/main/events/next-event-light.yaml) of sdwa5-3d. The
Achenbach 18 stayed home. A speaker box gives each cabinet's RMS rating from the sdwa5-3d specs, the Tecnare's from
its type plate (1200 W LF, 350 W HF), and an arrow from an amplifier carries the sum of its cabinets. The amplifier
boxes carry no rating: the MM14K's 14 kW is for bridged mode at 4 Ω, and no rating at these loads is recorded for the
MM14K, the M60D or the TIP10000q. How the next event is set up is in the [event runbook](event-runbook.md).

#### All devices

![Krampustek 2026-12-19, all devices](routing/krampustek-full.svg)

#### Khadas VIM3, Soundcraft, PSL DSP amplifiers and Tecnare collapsed

![Krampustek 2026-12-19, Khadas VIM3, Soundcraft, PSL DSP amplifiers and Tecnare collapsed](routing/krampustek-level-1.svg)

#### Frames collapsed

![Krampustek 2026-12-19, frames collapsed](routing/krampustek-overview.svg)

## Inside the 8x8

The order of the processing as measured on 2026-09-29; the numbers are in
[protocol.md](protocol.md#signal-chain). The filters, delay and polarity follow `Chain::output()`, the model,
not a measured order of its parts.

![Inside the 8x8, all functions](routing/inside-8x8-full.svg)

## Earlier rigs

### MARK Salzburg

The diagram shows the patch of 2026-09-19 with the Achenbach 18 on the spare OUT8, as
[`signal-chain.md`](https://github.com/SdWa5/3d/blob/main/docs/signal-chain.md) of sdwa5-3d records it. On 2026-12-12
MARK ran indoors without the Achenbach 18 and without the video mapping, because the panel connection of OUT8 was
broken from 2026-09-28 until its repair on 2026-12-16. OUT6 feeds the DCX2496, so while tuning OUT7 leaves the video
mapping and loops into IN6 of the UMC1820 as the reference, the default of `sdwa5-dsp:tune --rig=device` since
1.18.0. One DJ controller is SdWa5's Pioneer XDJ-RR; whether 2 × Reloop RP-7000 MK2 played into an Allen & Heath
Xone:92 as the live mixer is not recorded.

#### All devices

![MARK Salzburg, all devices](routing/mark-full.svg)

#### Frames collapsed

![MARK Salzburg, frames collapsed](routing/mark-overview.svg)

MARK and Krampustek ran on the VIM3 ([vim3.md](vim3.md)), with the editor in a browser over the crew wifi. The wizard
records where it runs, so the UMC1820 hangs on the VIM3 next to the 8x8. The Flexy and SKRAM split over the MM14K
channels as in September; one channel takes up to three cabinets. The Flexy, SKRAM and Achenbach each have two inputs
wired in parallel, so their arrows name no input. The mic inputs are those of the bench rig.

The sums at the arrows are where the limiters held at MARK Salzburg in September, 34.30 kW in all. The gains are
September's too, and they rest on an 18 dBu ceiling of the 8x8 that the bench did not confirm (SIG-7 of sdwa5-3d).
Limiter thresholds, delays and crossovers per output are in
[the table of that patch](https://github.com/SdWa5/3d/blob/main/docs/signal-chain.md#the-table).

### Home laptop rig

Home sessions A and B of the tuning plan (take JSON `rig laptop`, map `out1` to channel 1 and `out2` to channel
2). The bridge runs on the simulated 8x8. `LaptopRig` applies each output's filters, polarity, delay and gain by
`Chain::output()`, without the compressor, and plays and records through the notebook's sound card
`plughw:CARD=PCH,DEV=0`. `arecord` captures both channels of the Front Mic jack; channel 1 is analysed, and
channel 2 carries the same capsule. The geometry is on the [Home rig](home-rig.html) page.

#### All devices

![Home laptop rig, all devices](routing/home-full.svg)

#### sdwa5-dsp collapsed

![Home laptop rig, sdwa5-dsp collapsed](routing/home-level-1.svg)

#### Frames collapsed

![Home laptop rig, frames collapsed](routing/home-overview.svg)

Out1 feeds the left box and Out2 the right one, as seen from the listening spot; a beep on channel 1 confirmed
it on 2026-12-09.

### Bench rig

The measurements of 2026-09-28 and 29 ([Setup](measurements.md#setup)). Output 8 of the rack's panel has a
broken connection, so OUT6 is the reference loopback (B1). The amplifiers were on for the speaker tests only.
The 8x8 makes its own test tone and converts on its own outputs, so its frame spans the source and processor
columns. The notes do not say which
amplifier drove the Achenbach 18 on Out6, most likely a TIP10000q channel.

#### All devices

![Bench rig, all devices](routing/bench-full.svg)

#### Frames collapsed

![Bench rig, frames collapsed](routing/bench-overview.svg)

## How to read and regenerate the diagrams

The diagrams follow the
[diagram conventions of the SdWa5 docs](https://github.com/SdWa5/docs/blob/main/docs/sound-reinforcement/01-signals-and-systems.md#diagram-conventions-in-this-book).
A box is a device or a function, a solid arrow carries audio and a dashed arrow carries control. Each column holds one
device type, named under the diagram, so a box of the same purpose sits in the same place in every diagram, and the
signal goes out along the top and comes back along the bottom. Measurement mics have a Mic column of their own after
the amplifiers, next to the speakers they hear. A device whose parts are drawn is a frame with its name in italics, a
control link ends at the device, and a frame with a bold name holds the devices of one system. Arrow labels name the
output and input IDs, 8x8 ports in upper case (`OUT3`, `IN5`), and the Tecnare frame shows its NL4 input, pins 1± to
the woofer and 2± through the passive 6.5 kHz crossover to MF and HF. Each rig comes in one view per frame depth, from
all devices to every frame collapsed. A collapsed frame reaches across every column its devices stand in, and its arrows
leave and enter at the column of the device they belong to; with all devices in one column it is a single box.

The diagrams are drawn from `docs/routing/<rig>.yaml`; after an edit run `ddev exec bin/console
sdwa5-dsp:render-routing`, then `tools/render-docs.sh`, which renders this page as `routing.html`. Each view folds; the
first of each rig is open, except under Earlier rigs, and a click on a diagram opens it full size.
