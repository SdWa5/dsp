# Routing

The signal paths of the rigs this repository measures with, drawn after the
[diagram conventions of the SdWa5 docs](https://github.com/SdWa5/docs/blob/main/docs/sound-reinforcement/01-signals-and-systems.md#diagram-conventions-in-this-book).
A box is a device or a function, a solid arrow carries audio and a dotted arrow carries control. Each column holds
one device type, so a box of the same purpose sits in the same place in every diagram, and the signal goes out
along the top row and comes back along the bottom row. The page is the source of `routing.html`; after an edit
run `ddev exec bin/console sdwa5-dsp:render-docs`.

## Home laptop rig

Home sessions A and B of the tuning plan (take JSON `rig laptop`, map `out1` to channel 1 and `out2` to channel
2). The bridge runs on the simulated 8x8. `LaptopRig` applies each output's filters, polarity, delay and gain by
`Chain::output()`, without the compressor, and plays and records through the notebook's sound card
`plughw:CARD=PCH,DEV=0`. `arecord` captures both channels of the Front Mic jack; channel 1 is analysed, and
channel 2 carries the same capsule. The geometry is on [`home-rig.html`](home-rig.html).

```mermaid
block-beta
    columns 11
    h1["Computer"] space h2["Processor"] space h3["Converter"] space h4["Amplifier"] space h5["Transducer"] space h6["Acoustics"]
    bridge["sdwa5-dsp<br>bridge on Demo<br>simulated 8x8"]
    space
    rig["LaptopRig<br>Chain::output()<br>no compressor"]
    space
    play["Sound card<br>playback, PCH"]
    space
    amp["Rotel<br>RA-820AX"]
    space
    spk["Bose 301<br>left and right"]
    space
    room["Room"]
    space:11
    rec["arecord<br>channel 1"]
    space:3
    capture["Sound card<br>capture, PCH<br>Front Mic jack<br>Boost 30 dB"]
    space:3
    mic["Headset mic<br>at P1"]
    space:2

    bridge -. "state" .-> rig
    rig -- "Out1, Out2" --> play
    play -- "ch 1, ch 2" --> amp
    amp -- "left, right" --> spk
    spk --> room
    room --> mic
    mic --> capture
    capture --> rec

    classDef header fill:none,stroke:none,font-weight:bold
    class h1,h2,h3,h4,h5,h6 header
```

## Bench rig

The measurements of 2026-09-28 and 29 ([Setup](measurements.md#setup)). Output 8 of the rack's panel has a
broken connection, so OUT6 is the reference loopback (B1). The amplifiers were on for the speaker tests only.

```mermaid
block-beta
    columns 11
    h1["Computer"] space h2["Processor"] space h3["Converter"] space h4["Amplifier"] space h5["Transducer"] space h6["Acoustics"]
    bridge["sdwa5-dsp<br>bridge in ddev"]
    space
    dsp["8x8<br>see below"]
    space
    outs["8x8 outputs"]
    space
    amp["Amplifiers<br>speaker tests"]
    space
    spk["Speakers"]
    space
    room["Room"]
    space:11
    rec["arecord<br>in ddev<br>48 kHz S32_LE"]
    space:3
    umc["UMC1820<br>IN5, IN6 line<br>IN1, IN2 mic"]
    space:3
    mics["Mic 1 on IN1<br>mic 2 on IN2"]
    space:2

    bridge -. "USB" .-> dsp
    dsp --> outs
    outs -- "OUT7 to IN5<br>OUT6 to IN6" --> umc
    outs --> amp
    amp --> spk
    spk --> room
    room --> mics
    mics --> umc
    umc --> rec

    classDef header fill:none,stroke:none,font-weight:bold
    class h1,h2,h3,h4,h5,h6 header
```

## Inside the 8x8

The order of the processing as measured on 2026-09-29; the numbers are in
[protocol.md](protocol.md#signal-chain). The filters, delay and polarity follow `Chain::output()`, the model,
not a measured order of its parts.

```mermaid
block-beta
    columns 11
    h1["Source"] space h2["Input channel"] space h3["Routing"] space h4["Output channel"] space h5["Dynamics"] space h6["Output"]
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
    space:11
    input["Input"]
    space
    mute["Input mute"]
    space:3
    outgain["Output gain"]
    space:5

    tone --> gain
    input --> gain
    gain --> mute
    mute --> matrix
    matrix --> chain
    chain --> outgain
    outgain --> comp
    comp --> output

    classDef header fill:none,stroke:none,font-weight:bold
    class h1,h2,h3,h4,h5,h6 header
```

## Event rig

The patch of each event is in [`signal-chain.md`](https://github.com/SdWa5/3d/blob/main/docs/signal-chain.md)
of sdwa5-3d, and the output plan for 2026-12-19 is item 6 under [Event 2026-12-19](../TODO.md#event-2026-12-19) in `TODO.md`.
