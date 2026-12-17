# Routing

The signal paths of the rigs this repository measures with, drawn after the
[diagram conventions of the SdWa5 docs](https://github.com/SdWa5/docs/blob/main/docs/sound-reinforcement/01-signals-and-systems.md#diagram-conventions-in-this-book).
A box is a device or a function, a solid arrow carries audio and a dashed arrow carries control. Each column holds
one device type, named under the diagram, so a box of the same purpose sits in the same place in every diagram,
and the signal goes out along the top and comes back along the bottom. Measurement mics have a Mic column of their own after the amplifiers, next to the speakers they hear. A device whose parts are drawn is a frame
with its name in italics, a control link ends at the device, and a frame with a bold name holds the devices of
one system. Arrow labels name the output and input IDs, 8x8 ports in upper case (`OUT3`, `IN5`), and the
Tecnare frame shows its NL4 input, pins 1± to the woofer and 2± through the passive 6.5 kHz crossover to MF and
HF. Each rig comes in one view per frame depth, from all devices to every frame collapsed into one box.
The diagrams are drawn from `docs/routing/<rig>.yaml`; after an edit run
`ddev exec bin/console sdwa5-dsp:render-routing`, then `ddev exec bin/console sdwa5-dsp:render-docs`, which
renders this page as `routing.html`. Each view folds; the first of each rig is open, and a click on a diagram
opens it full size.

## Home laptop rig

Home sessions A and B of the tuning plan (take JSON `rig laptop`, map `out1` to channel 1 and `out2` to channel
2). The bridge runs on the simulated 8x8. `LaptopRig` applies each output's filters, polarity, delay and gain by
`Chain::output()`, without the compressor, and plays and records through the notebook's sound card
`plughw:CARD=PCH,DEV=0`. `arecord` captures both channels of the Front Mic jack; channel 1 is analysed, and
channel 2 carries the same capsule. The geometry is on the [Home rig](home-rig.html) tab.

#### All devices

![Home laptop rig, all devices](routing/home-full.svg)

#### sdwa5-dsp collapsed

![Home laptop rig, sdwa5-dsp collapsed](routing/home-level-1.svg)

#### Frames collapsed

![Home laptop rig, frames collapsed](routing/home-overview.svg)

Out1 feeds the left box and Out2 the right one, as seen from the listening spot; a beep on channel 1 confirmed
it on 2026-12-09.

## Bench rig

The measurements of 2026-09-28 and 29 ([Setup](measurements.md#setup)). Output 8 of the rack's panel has a
broken connection, so OUT6 is the reference loopback (B1). The amplifiers were on for the speaker tests only.
The 8x8 makes its own test tone and converts on its own outputs, so its frame spans the source and processor
columns. The notes do not say which
amplifier drove the Achenbach 18 on Out6, most likely a TIP10000q channel.

#### All devices

![Bench rig, all devices](routing/bench-full.svg)

#### Frames collapsed

![Bench rig, frames collapsed](routing/bench-overview.svg)

## Inside the 8x8

The order of the processing as measured on 2026-09-29; the numbers are in
[protocol.md](protocol.md#signal-chain). The filters, delay and polarity follow `Chain::output()`, the model,
not a measured order of its parts.

![Inside the 8x8, all functions](routing/inside-8x8-full.svg)

## Event rig

### MARK Salzburg

The patch of each event is in [`signal-chain.md`](https://github.com/SdWa5/3d/blob/main/docs/signal-chain.md)
of sdwa5-3d. MARK Salzburg follows on 2026-12-12, indoors, and Krampustek, together with PSL and Innschleife, on
2026-12-19, indoors at Gasthof Gut Staudham near Wasserburg. The diagram shows the MARK Salzburg patch of 2026-09-19 with the Achenbach 18 on the spare OUT8. Its panel connection is broken since 2026-09-28 and is repaired before the event (TODO).
OUT6 feeds the DCX2496, so while tuning OUT7 leaves the video mapping and loops into IN6 of the UMC1820 as the
reference, the default of `sdwa5-dsp:tune --rig=device` since 1.18.0. One DJ controller is SdWa5's Pioneer
XDJ-RR; 2 × Reloop RP-7000 MK2 into an Allen & Heath Xone:92 as the live mixer are possible (owner, 2026-12-09).

#### All devices

![MARK Salzburg, all devices](routing/mark-full.svg)

#### Frames collapsed

![MARK Salzburg, frames collapsed](routing/mark-overview.svg)

Both events run on the VIM3 ([vim3.md](vim3.md)), and the editor opens in a browser over the crew wifi. The
wizard records where it runs, so the UMC1820 hangs on the VIM3 next to the 8x8. The video mapping machine gets
OUT7 back after the tuning. The counts are the owner's of 2026-12-09: MARK brings 6 Achenbach 18 and Krampustek none; they name no
Eighteensound 2-way. The Flexy
and SKRAM split over the MM14K channels as in September; one channel takes up to three cabinets. The Flexy,
SKRAM and Achenbach each have two inputs wired in parallel, so their arrows name no input. The mic inputs are
those of the bench rig.

A speaker box gives each cabinet's RMS rating from the sdwa5-3d specs, the Tecnare's from its type plate
(1200 W LF, 350 W HF). An arrow from an amplifier carries the sum of its cabinets, which is where the limiters
held at MARK Salzburg in September, 34.30 kW in all. The gains are September's too, and they rest on
an 18 dBu ceiling of the 8x8 that the bench did not confirm (SIG-7 of sdwa5-3d). Limiter thresholds, delays
and crossovers per output are in [the table of that patch](https://github.com/SdWa5/3d/blob/main/docs/signal-chain.md#the-table);
for 2026-12-19 the tuning sets them. The amplifier boxes carry no rating: the MM14K's 14 kW is for bridged mode at 4 Ω, and
no rating at these loads is recorded for the MM14K, the M60D or the TIP10000q.

### Krampustek 2026-12-19

Krampustek runs on 2026-12-19 together with PSL and Innschleife (owner, 2026-12-09). The Pioneer XDJ-RR of
SdWa5, possibly 2 × Reloop RP-7000 MK2, other DJ controllers, the Korg Electribe ESX-1 and EMX-1 and other
sources play into the DJ mixers at the booth, possibly an Allen & Heath Xone:92. Their two L, R pairs run as
4 × XLR over a CAT core to PSL's Soundcraft mixer, which stands behind at the amplifiers and is PSL's stagebox
and only DSP (PSL, 2026-12-09). PSL controls it wirelessly from a computer of its own; the VIM3 does not control
it. The Soundcraft feeds the 8x8 of SdWa5, PSL's DSP amplifiers and the Innschleife DSP. PSL measures its own system, the
wall next to SdWa5's, with a measurement mic into a MOTU M2 audio interface (PSL and owner, 2026-12-10), probably
on the computer that controls the Soundcraft (owner, 2026-12-10); SdWa5 measures its own system itself. Which
amplifiers and which mic PSL brings, and whether the amplifiers take a digital input, is open, so
their frame has no AD/DA part yet. The PSL and
Innschleife cabinets are those of the event file
[`events/next-event-light.yaml`](https://github.com/SdWa5/3d/blob/main/events/next-event-light.yaml) of
sdwa5-3d; the stagebox outputs are not known yet. SdWa5, PSL and Innschleife each have a frame. The Achenbach 18
stays home. The rest is the MARK Salzburg patch above. Setup, restore of the show base and the pre-event check
are in the [event runbook](event-runbook.md).

#### All devices

![Krampustek 2026-12-19, all devices](routing/krampustek-full.svg)

#### Khadas VIM3, Soundcraft, PSL DSP amplifiers and Tecnare collapsed

![Krampustek 2026-12-19, Khadas VIM3, Soundcraft, PSL DSP amplifiers and Tecnare collapsed](routing/krampustek-level-1.svg)

#### Frames collapsed

![Krampustek 2026-12-19, frames collapsed](routing/krampustek-overview.svg)
