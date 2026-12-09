# Routing

The signal paths of the rigs this repository measures with, drawn after the
[diagram conventions of the SdWa5 docs](https://github.com/SdWa5/docs/blob/main/docs/sound-reinforcement/01-signals-and-systems.md#diagram-conventions-in-this-book).
A box is a device or a function, a solid arrow carries audio and a dotted arrow carries control. Each column holds
one device type, so a box of the same purpose sits in the same place in every diagram, and the signal goes out
along the top row and comes back along the bottom row. A frame holds the boxes of one device, named in italics
inside it: the notebook in both rigs. The page is the source of `routing.html`; after an edit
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
    columns 11
    block:hleft:5
        columns 5
        hC["<br><br><br><br><br><br><br><br><br><br>Computer"] space hP["<br><br><br><br><br><br><br><br><br><br>Processor"] space hV["<br><br><br><br><br><br><br><br><br><br>AD/DA converter"]
    end
    space
    block:hright:5
        columns 5
        hA["<br><br><br><br><br><br><br><br><br><br>Amplifier"] space hT["<br><br><br><br><br><br><br><br><br><br>Transducer"] space hR["<br><br><br><br><br><br><br><br><br><br>Acoustics"]
    end
    block:notebook:5
        columns 5
        bridge["sdwa5-dsp<br>bridge on Demo<br>simulated 8x8"]
        space
        rig["LaptopRig<br>Chain::output()<br>no compressor"]
        space
        play["Sound card<br>playback, PCH"]
        space:2
        nb["Notebook"]
        space:2
        rec["arecord<br>channel 1"]
        space:3
        capture["Sound card<br>Front Mic in<br>Boost 30 dB"]
    end
    space
    block:open:5
        columns 5
        amp["Rotel<br>RA-820AX"]
        space
        spk["Bose 301<br>left and right"]
        space
        room["Room"]
        space:5
        space:2
        mic["Headset mic<br>at P1<br>one capsule"]
        space:2
    end

    bridge -. "state" .-> rig
    rig -- "Out1, Out2" --> play
    play -- "ch 1, ch 2" --> amp
    amp -- "left, right" --> spk
    spk --> room
    room --> mic
    mic --> capture
    capture --> rec

    classDef header fill:none,stroke:none,font-weight:bold
    classDef open fill:none,stroke:none
    classDef device fill:none,stroke:#888,stroke-width:2px
    class hC,hP,hV,hA,hT,hR header
    class open,hleft,hright open
    classDef devicename fill:none,stroke:none,font-style:italic
    class notebook device
    class nb devicename
```

## Bench rig

The measurements of 2026-09-28 and 29 ([Setup](measurements.md#setup)). Output 8 of the rack's panel has a
broken connection, so OUT6 is the reference loopback (B1). The amplifiers were on for the speaker tests only.
The 8x8 converts on its own outputs, so it is one box in the processor column. The notes do not say which
amplifier drove the Achenbach 18 on Out6, most likely a TIP10000q channel.

```mermaid
block-beta
    %% Layout: every top-level item is a block group, and the tallest box of each group has three lines, so the
    %% rows line up. The header groups get the height of the box groups below them; ten leading breaks push each
    %% header down to its frame. A frame covers whole columns; a spanned box inside a group breaks the grid.
    columns 11
    block:hleft:1
        columns 1
        hC["<br><br><br><br><br><br><br><br><br><br>Computer"]
    end
    space
    block:hright:9
        columns 9
        hP["<br><br><br><br><br><br><br><br><br><br>Processor"] space hV["<br><br><br><br><br><br><br><br><br><br>AD/DA converter"] space hA["<br><br><br><br><br><br><br><br><br><br>Amplifier"] space hT["<br><br><br><br><br><br><br><br><br><br>Transducer"] space hR["<br><br><br><br><br><br><br><br><br><br>Acoustics"]
    end
    block:computer:1
        columns 1
        bridge["sdwa5-dsp<br>bridge in ddev<br>USB to the 8x8"]
        pc["Notebook"]
        rec["arecord<br>in ddev<br>48 kHz S32_LE"]
    end
    space
    block:open:9
        columns 9
        dsp["8x8<br>DSP, outputs<br>see below"]
        space:3
        amp["TIP10000q<br>MM14K #1, #4"]
        space
        spk["Tecnare L<br>Flexy, SKRAM<br>Achenbach 18"]
        space
        room["Room"]
        space:9
        space:2
        umc["UMC1820<br>IN5, IN6 line<br>IN1, IN2 mic"]
        space:3
        mics["Mic 1 on IN1<br>mic 2 on IN2"]
        space:2
    end

    bridge -.-> dsp
    dsp -- "Out1 to Out4<br>Out6" --> amp
    spk --> room
    amp --> spk
    room --> mics
    mics --> umc
    dsp -- "OUT7 to IN5<br>OUT6 to IN6" --> umc
    umc --> rec

    classDef header fill:none,stroke:none,font-weight:bold
    classDef open fill:none,stroke:none
    classDef device fill:none,stroke:#888,stroke-width:2px
    class hC,hP,hV,hA,hT,hR header
    class open,hleft,hright open
    classDef devicename fill:none,stroke:none,font-style:italic
    class computer device
    class pc devicename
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

The patch of each event is in [`signal-chain.md`](https://github.com/SdWa5/3d/blob/main/docs/signal-chain.md)
of sdwa5-3d. MARK Salzburg follows on 2026-12-12 and Krampustek, together with PSL and Innschleife, on
2026-12-19. The diagram shows the MARK Salzburg patch of 2026-09-19 with the Achenbach 18 on the spare OUT8, as
planned for 2026-12-19. OUT6 feeds the DCX2496, so while tuning OUT7 leaves the video mapping and loops into IN6 of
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
    block:ehright:9
        columns 9
        ehP["<br><br><br><br><br><br><br><br><br><br>Processor"] space ehV["<br><br><br><br><br><br><br><br><br><br>AD/DA converter"] space ehA["<br><br><br><br><br><br><br><br><br><br>Amplifier"] space ehT["<br><br><br><br><br><br><br><br><br><br>Transducer"] space ehR["<br><br><br><br><br><br><br><br><br><br>Acoustics"]
    end
    block:ecomputer:1
        columns 1
        ebridge["sdwa5-dsp<br>bridge<br>USB to the 8x8"]
        epc["VIM3"]
        erec["arecord<br>48 kHz<br>USB to the UMC1820"]
    end
    space
    block:eopen:9
        columns 9
        edsp["8x8<br>OUT1/OUT2 bus loop<br>to IN1/IN2"]
        space:3
        emm13["MM14K #1 to #3"]
        space
        eflexy["Flexy"]
        space
        eroom["Room / open air"]
        space:4
        emm4["MM14K #4"]
        space
        eskram["SKRAM"]
        space:2
        space:4
        eachamp["Achenbach amp<br>M60D, else MM14K"]
        space
        ea18["Achenbach 18"]
        space:2
        edcx["DCX2496<br>IN_A, IN_B<br>from OUT5, OUT6"]
        space:3
        etip["TIP10000q<br>from DCX OUT1 to OUT4"]
        space
        etec["Tecnare M2122 L, R"]
        space:2
        space:9
        space:2
        eumc["UMC1820<br>IN6 line: reference<br>IN1, IN2 mic"]
        space:3
        emics["Mic 1 on IN1<br>mic 2 on IN2"]
        space:2
    end

    ebridge -.-> edsp
    edsp -- "OUT3" --> emm13
    edsp -- "OUT4" --> emm4
    edsp --> edcx
    edcx --> etip
    edsp -- "OUT8" --> eachamp
    emm13 --> eflexy
    emm4 --> eskram
    etip --> etec
    eachamp --> ea18
    eflexy --> eroom
    eskram --> eroom
    etec --> eroom
    ea18 --> eroom
    eroom --> emics
    emics --> eumc
    edsp -- "OUT7 to IN6<br>while tuning" --> eumc
    eumc --> erec

    classDef header fill:none,stroke:none,font-weight:bold
    classDef open fill:none,stroke:none
    classDef device fill:none,stroke:#888,stroke-width:2px
    class ehC,ehP,ehV,ehA,ehT,ehR header
    class eopen,ehleft,ehright open
    classDef devicename fill:none,stroke:none,font-style:italic
    class ecomputer device
    class epc devicename
```

Both events run on the VIM3 ([vim3.md](vim3.md)), and the editor opens in a browser over the crew wifi. The
wizard records where it runs, so the UMC1820 hangs on the VIM3 next to the 8x8. The video mapping machine gets
OUT7 back after the tuning. Where the Eighteensound 2-ways and a third Tecnare go is not decided; the mic inputs
are those of the bench rig.
