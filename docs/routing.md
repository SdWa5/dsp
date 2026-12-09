# Routing

The signal paths of the rigs this repository measures with, drawn after the
[diagram conventions of the SdWa5 docs](https://github.com/SdWa5/docs/blob/main/docs/sound-reinforcement/01-signals-and-systems.md#diagram-conventions-in-this-book).
A box is a device or a function, a solid arrow carries audio and a dotted arrow carries control. Each column holds
one device type, so a box of the same purpose sits in the same place in every diagram, and the signal goes out
along the top row and comes back along the bottom row. A frame holds the boxes of one device, named in italics
inside it: the notebook in every rig and the 8x8 on the bench. The page is the source of `routing.html`; after an edit
run `ddev exec bin/console sdwa5-dsp:render-docs`.

## Home laptop rig

Home sessions A and B of the tuning plan (take JSON `rig laptop`, map `out1` to channel 1 and `out2` to channel
2). The bridge runs on the simulated 8x8. `LaptopRig` applies each output's filters, polarity, delay and gain by
`Chain::output()`, without the compressor, and plays and records through the notebook's sound card
`plughw:CARD=PCH,DEV=0`. `arecord` captures both channels of the Front Mic jack; channel 1 is analysed, and
channel 2 carries the same capsule. The geometry is on the [Rig geometry](home-rig.html) tab.

```mermaid
block-beta
    %% Layout: every top-level item is a block group, and the tallest box of each group has three lines, so the
    %% rows line up. The header groups get the height of the box groups below them; ten leading breaks push each
    %% header down to its frame. A frame covers whole columns; a spanned box inside a group breaks the grid.
    columns 13
    block:hleft:7
        columns 7
        hC["<br><br><br><br><br><br><br><br><br><br>Computer"] space hS["<br><br><br><br><br><br><br><br><br><br>Source"] space hP["<br><br><br><br><br><br><br><br><br><br>Processor"] space hV["<br><br><br><br><br><br><br><br><br><br>AD/DA converter"]
    end
    space
    block:hright:5
        columns 5
        hA["<br><br><br><br><br><br><br><br><br><br>Amplifier"] space hT["<br><br><br><br><br><br><br><br><br><br>Transducer"] space hR["<br><br><br><br><br><br><br><br><br><br>Acoustics"]
    end
    block:notebook:7
        columns 7
        bridge["sdwa5-dsp<br>bridge on Demo<br>simulated 8x8"]
        space:3
        rig["LaptopRig<br>Chain::output()<br>no compressor"]
        space
        play["Sound card<br>playback, PCH"]
        space:2
        src["Pink noise<br>Excitation::pinkPeriod<br>−20 dBFS RMS"]
        space
        nb["Notebook"]
        space:2
        rec["arecord"]
        space:5
        capture["Sound card<br>capture, PCH<br>Boost 30 dB"]
    end
    space
    block:open:5
        columns 5
        amp["Rotel<br>RA-820AX"]
        space
        spkl["Bose 301 Series II<br>left"]
        space
        room["Room"]
        space:2
        spkr["Bose 301 Series II<br>right"]
        space:2
        space:2
        mic["JBL gaming<br>headset mic<br>one capsule"]
        space:2
    end

    bridge -. "state" .-> rig
    src --> rig
    rig -- "Out1, Out2<br>to ch 1, ch 2" --> play
    play -- "ch 1, ch 2<br>to AV/AUX" --> amp
    amp -- "left" --> spkl
    amp -- "right" --> spkr
    spkl --> room
    spkr --> room
    room --> mic
    mic -- "Front Mic in" --> capture
    capture -- "channel 1" --> rec

    classDef header fill:none,stroke:none,font-weight:bold
    classDef open fill:none,stroke:none
    classDef device fill:none,stroke:#888,stroke-width:2px
    class hC,hS,hP,hV,hA,hT,hR header
    class open,hleft,hright open
    classDef devicename fill:none,stroke:none,font-style:italic
    class notebook device
    class nb devicename
```

Out1 feeds the left box and Out2 the right one, as seen from the listening spot; a beep on channel 1 confirmed
it on 2026-12-09.

## Bench rig

The measurements of 2026-09-28 and 29 ([Setup](measurements.md#setup)). Output 8 of the rack's panel has a
broken connection, so OUT6 is the reference loopback (B1). The amplifiers were on for the speaker tests only.
The 8x8 makes its own test tone and converts on its own outputs, so its frame spans the source and processor
columns. The notes do not say which
amplifier drove the Achenbach 18 on Out6, most likely a TIP10000q channel.

```mermaid
block-beta
    %% Layout: every top-level item is a block group, and the tallest box of each group has three lines, so the
    %% rows line up. The header groups get the height of the box groups below them; ten leading breaks push each
    %% header down to its frame. A frame covers whole columns; a spanned box inside a group breaks the grid.
    columns 13
    block:hleft:1
        columns 1
        hC["<br><br><br><br><br><br><br><br><br><br>Computer"]
    end
    space
    block:hmid:3
        columns 3
        hS["<br><br><br><br><br><br><br><br><br><br>Source"] space hP["<br><br><br><br><br><br><br><br><br><br>Processor"]
    end
    space
    block:hright:7
        columns 7
        hV["<br><br><br><br><br><br><br><br><br><br>AD/DA converter"] space hA["<br><br><br><br><br><br><br><br><br><br>Amplifier"] space hT["<br><br><br><br><br><br><br><br><br><br>Transducer"] space hR["<br><br><br><br><br><br><br><br><br><br>Acoustics"]
    end
    block:computer:1
        columns 1
        bridge["sdwa5-dsp<br>bridge in ddev"]
        pc["Notebook"]
        rec["arecord<br>in ddev<br>48 kHz S32_LE"]
    end
    space
    block:box8x8:3
        columns 3
        space:2
        dsp["DSP<br>outputs<br>see below"]
        tone["Pink<br>test tone"]
        space
        name8x8["t.racks 8x8 Matrix"]
        space:3
    end
    space
    block:open:7
        columns 7
        space:2
        tip["Tulun TIP10000q"]
        space
        tec["Tecnare L<br>woofer, horn"]
        space
        room["Room"]
        space:2
        mm1["GISEN MM14K #1"]
        space
        flexy["Flexy"]
        space:2
        space:2
        mm4["GISEN MM14K #4"]
        space
        skram["SKRAM"]
        space:2
        space:2
        a18amp["Amplifier<br>not noted"]
        space
        a18["Achenbach 18"]
        space:2
        space:7
        umc["Behringer UMC1820"]
        space:3
        mics["2 × Behringer<br>ECM8000"]
        space:2
    end

    bridge -. "USB" .-> box8x8
    tone --> dsp
    dsp -- "Out1, Out2" --> tip
    dsp -- "Out3" --> mm1
    dsp -- "Out4" --> mm4
    dsp -- "Out6" --> a18amp
    tip -- "ch 1 woofer<br>ch 2 horn" --> tec
    mm1 -- "channel A" --> flexy
    mm4 --> skram
    a18amp --> a18
    tec --> room
    flexy --> room
    skram --> room
    a18 --> room
    room --> mics
    mics -- "IN1, IN2" --> umc
    dsp -- "OUT7 to IN5<br>OUT6 to IN6" --> umc
    umc -- "USB" --> rec

    classDef header fill:none,stroke:none,font-weight:bold
    classDef open fill:none,stroke:none
    classDef device fill:none,stroke:#888,stroke-width:2px
    class hC,hS,hP,hV,hA,hT,hR header
    class open,hleft,hmid,hright open
    classDef devicename fill:none,stroke:none,font-style:italic
    class computer,box8x8 device
    class pc,name8x8 devicename
```

## Inside the 8x8

The order of the processing as measured on 2026-09-29; the numbers are in
[protocol.md](protocol.md#signal-chain). The filters, delay and polarity follow `Chain::output()`, the model,
not a measured order of its parts.

```mermaid
block-beta
    columns 13
    h1["Source"] space h2["Input channel"] space h3["Routing"] space h4["Output channel"] space h5["Dynamics"] space h6["Output"] space h7["Destination"]
    tone["Test tone<br>generator"]
    space
    gain["Input gain"]
    space
    matrix["Routing<br>matrix"]
    space
    chain["Filters, delay,<br>polarity"]
    space
    comp["Compressor<br>and limiter"]
    space
    output["Output"]
    space
    dest["Output<br>signal"]
    space:13
    input["Input<br>signal"]
    space
    mute["Input mute"]
    space:3
    outgain["Output gain"]
    space:6

    tone --> gain
    input --> gain
    gain --> mute
    mute --> matrix
    matrix --> chain
    chain --> outgain
    outgain --> comp
    comp --> output
    output --> dest

    classDef header fill:none,stroke:none,font-weight:bold
    class h1,h2,h3,h4,h5,h6,h7 header
```

## Event rig

### MARK Salzburg

The patch of each event is in [`signal-chain.md`](https://github.com/SdWa5/3d/blob/main/docs/signal-chain.md)
of sdwa5-3d. MARK Salzburg follows on 2026-12-12 and Krampustek, together with PSL and Innschleife, on
2026-12-19. The diagram shows the MARK Salzburg patch of 2026-09-19 with the Achenbach 18 on the spare OUT8. OUT6 feeds the DCX2496, so while tuning OUT7 leaves the video mapping and loops into IN6 of
the UMC1820 as the reference, the default of `sdwa5-dsp:tune --rig=device` since 1.18.0.

```mermaid
block-beta
    %% Layout as the bench rig diagram: every top-level item is a block group, the header groups get the height of
    %% the box groups below them, and leading breaks push each header down to its frame.
    columns 11
    block:ehleft:1
        columns 1
        ehC["<br><br><br><br><br><br><br><br><br><br>Computer"]
    end
    space
    block:ehright:11
        columns 11
        ehS["<br><br><br><br><br><br><br><br><br><br>Source"] space ehP["<br><br><br><br><br><br><br><br><br><br>Processor"] space ehV["<br><br><br><br><br><br><br><br><br><br>AD/DA converter"] space ehA["<br><br><br><br><br><br><br><br><br><br>Amplifier"] space ehT["<br><br><br><br><br><br><br><br><br><br>Transducer"] space ehR["<br><br><br><br><br><br><br><br><br><br>Acoustics"]
    end
    block:ecomputer:1
        columns 1
        ebridge["sdwa5-dsp<br>bridge"]
        epc["Khadas VIM3"]
        erec["arecord<br>48 kHz"]
    end
    space
    block:eopen:11
        columns 11
        space:2
        edsp["t.racks 8x8 Matrix<br>OUT1/OUT2 bus loop<br>to IN1/IN2"]
        space:3
        emm13["GISEN MM14K, 32 dB<br>#1 → #2 → #3<br>input linked through"]
        space
        eflexy["12 × Flexy<br>1.80 kW, 8 Ω each"]
        space
        eroom["Room / open air"]
        edj["DJ<br>mixer"]
        space:5
        emm4["GISEN MM14K #4<br>32 dB"]
        space
        eskram["2 × SKRAM<br>1.80 kW, 8 Ω each"]
        space:2
        space:6
        eachamp["GISEN M60D<br>else MM14K"]
        space
        ea18["6 × Achenbach 18<br>1.00 kW, 8 Ω each"]
        space:2
        space:2
        edcx["Behringer DCX2496"]
        space:3
        etip["Tulun TIP10000q<br>26 dB"]
        space
        etec["2 × Tecnare M2122<br>1.55 kW each<br>LF 4 Ω, HF 8 Ω"]
        space:2
        space:11
        space:4
        eumc["Behringer UMC1820"]
        space:3
        emics["2 × Behringer<br>ECM8000"]
        space:2
    end

    edj -- "L, R<br>to IN3, IN4" --> edsp
    ebridge -. "USB" .-> edsp
    edsp -- "OUT3 to #1 channel A" --> emm13
    edsp -- "OUT4 to channel A" --> emm4
    edsp -- "OUT5, OUT6<br>to IN_A, IN_B" --> edcx
    edcx -- "OUT1 to OUT4<br>to channels 1 to 4" --> etip
    edsp -- "OUT8" --> eachamp
    emm13 -- "21.60 kW<br>6 channels × 2<br>4 Ω each" --> eflexy
    emm4 -- "3.60 kW<br>2 channels × 1<br>8 Ω each" --> eskram
    etip -- "3.10 kW<br>ch 1+2 L, 3+4 R<br>one NL4 each" --> etec
    eachamp -- "6.00 kW" --> ea18
    eflexy --> eroom
    eskram --> eroom
    etec --> eroom
    ea18 --> eroom
    eroom --> emics
    emics -- "IN1, IN2" --> eumc
    edsp -- "OUT7 to IN6<br>while tuning" --> eumc
    eumc -- "USB" --> erec

    classDef header fill:none,stroke:none,font-weight:bold
    classDef open fill:none,stroke:none
    classDef device fill:none,stroke:#888,stroke-width:2px
    class ehC,ehS,ehP,ehV,ehA,ehT,ehR header
    class eopen,ehleft,ehright open
    classDef devicename fill:none,stroke:none,font-style:italic
    class ecomputer device
    class epc devicename
```

Both events run on the VIM3 ([vim3.md](vim3.md)), and the editor opens in a browser over the crew wifi. The
wizard records where it runs, so the UMC1820 hangs on the VIM3 next to the 8x8. The video mapping machine gets
OUT7 back after the tuning. The counts are the owner's for 2026-12-19; they name no Eighteensound 2-way. The Flexy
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

Krampustek runs on 2026-12-19 together with PSL and Innschleife (owner, 2026-12-09). The DJ controller, the Korg
Electribe ESX-1 and EMX-1 and other sources play into a live mixer at the DJ booth, the mixer into the stagebox
of the PSL system, and the stagebox feeds the DSPs of all three systems: the
8x8 of SdWa5, the PSL DSP and the Innschleife DSP. PSL brings stagebox, DSP, amplifiers and speakers, Innschleife
DSP, amplifiers and speakers; their models, counts and the stagebox outputs are not known yet, so their boxes
carry the system name instead of a frame. The stagebox is mainly a processor with AD/DA converters, and PSL
controls it wirelessly from a computer of its own; the VIM3 does not control it. The live mixer gets a column of
its own, and the processors take two, the stagebox under Processor and the DSP of each system under System
processor, so the stagebox arrows cross no box. PSL's control computer is not drawn yet; the Graphviz redraw in `TODO.md` adds it. Boxes with a blue border are SdWa5's; a frame around them waits for the Graphviz redraw too. The Achenbach 18 stays home. The rest is the MARK Salzburg patch above.

```mermaid
block-beta
    %% Layout as the bench rig diagram: every top-level item is a block group, the header groups get the height of
    %% the box groups below them, and leading breaks push each header down to its frame.
    columns 15
    block:khleft:1
        columns 1
        khC["<br><br><br><br><br><br><br><br><br><br>Computer"]
    end
    space
    block:khright:15
        columns 15
        khS["<br><br><br><br><br><br><br><br><br><br>Source"] space khM["<br><br><br><br><br><br><br><br><br><br>Mixer"] space khP["<br><br><br><br><br><br><br><br><br><br>Processor"] space khP2["<br><br><br><br><br><br><br><br><br><br>System processor"] space khV["<br><br><br><br><br><br><br><br><br><br>AD/DA converter"] space khA["<br><br><br><br><br><br><br><br><br><br>Amplifier"] space khT["<br><br><br><br><br><br><br><br><br><br>Transducer"] space khR["<br><br><br><br><br><br><br><br><br><br>Acoustics"]
    end
    block:kcomputer:1
        columns 1
        kbridge["sdwa5-dsp<br>bridge"]
        kpc["Khadas VIM3"]
        krec["arecord<br>48 kHz"]
    end
    space
    block:kopen:15
        columns 15
        space:6
        kdsp["t.racks 8x8 Matrix<br>OUT1/OUT2 bus loop<br>to IN1/IN2"]
        space:3
        kmm13["GISEN MM14K, 32 dB<br>#1 → #2 → #3<br>input linked through"]
        space
        kflexy["12 × Flexy<br>1.80 kW, 8 Ω each"]
        space
        kroom["Room / open air"]
        kdj["DJ controller"]
        space:9
        kmm4["GISEN MM14K #4<br>32 dB"]
        space
        kskram["2 × SKRAM<br>1.80 kW, 8 Ω each"]
        space:2
        kesx["Korg Electribe<br>ESX-1, EMX-1"]
        space
        kmix["Live mixer<br>at the DJ booth"]
        space
        kstage["PSL stagebox<br>processor, AD/DA<br>wireless control"]
        space
        kdcx["Behringer DCX2496"]
        space:3
        ktip["Tulun TIP10000q<br>26 dB"]
        space
        ktec["2 × Tecnare M2122<br>1.55 kW each<br>LF 4 Ω, HF 8 Ω"]
        space:2
        kother["Other sources"]
        space:5
        kpsldsp["PSL DSP"]
        space:3
        kpslamp["PSL<br>amplifiers"]
        space
        kpslspk["PSL<br>speakers"]
        space:2
        space:6
        kinndsp["Innschleife DSP"]
        space:3
        kinnamp["Innschleife<br>amplifiers"]
        space
        kinnspk["Innschleife<br>speakers"]
        space:2
        space:15
        space:8
        kumc["Behringer UMC1820"]
        space:3
        kmics["2 × Behringer<br>ECM8000"]
        space:2
    end

    kdj --> kmix
    kesx --> kmix
    kother --> kmix
    kmix -- "L, R" --> kstage
    kstage -- "L, R<br>to IN3, IN4" --> kdsp
    kstage -- "L, R" --> kpsldsp
    kstage -- "L, R" --> kinndsp
    kpsldsp --> kpslamp
    kpslamp --> kpslspk
    kpslspk --> kroom
    kinndsp --> kinnamp
    kinnamp --> kinnspk
    kinnspk --> kroom
    kbridge -. "USB" .-> kdsp
    kdsp -- "OUT3 to #1 channel A" --> kmm13
    kdsp -- "OUT4 to channel A" --> kmm4
    kdsp -- "OUT5, OUT6<br>to IN_A, IN_B" --> kdcx
    kdcx -- "OUT1 to OUT4<br>to channels 1 to 4" --> ktip
    kmm13 -- "21.60 kW<br>6 channels × 2<br>4 Ω each" --> kflexy
    kmm4 -- "3.60 kW<br>2 channels × 1<br>8 Ω each" --> kskram
    ktip -- "3.10 kW<br>ch 1+2 L, 3+4 R<br>one NL4 each" --> ktec
    kflexy --> kroom
    kskram --> kroom
    ktec --> kroom
    kroom --> kmics
    kmics -- "IN1, IN2" --> kumc
    kdsp -- "OUT7 to IN6<br>while tuning" --> kumc
    kumc -- "USB" --> krec

    classDef header fill:none,stroke:none,font-weight:bold
    classDef open fill:none,stroke:none
    classDef device fill:none,stroke:#888,stroke-width:2px
    class khC,khS,khM,khP,khP2,khV,khA,khT,khR header
    class kopen,khleft,khright open
    classDef devicename fill:none,stroke:none,font-style:italic
    class kcomputer device
    class kpc devicename
    classDef sdwa5 stroke:#257de0,stroke-width:2px
    class kbridge,krec,kdsp,kdcx,kmm13,kmm4,ktip,kflexy,kskram,ktec,kumc,kmics sdwa5
```
