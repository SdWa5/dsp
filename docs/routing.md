# Routing

The signal paths of the rigs this repository measures with. A box is a device or a function, a solid arrow
carries audio and a dotted arrow carries control. The page is the source of `routing.html`; after an edit run
`ddev exec bin/console sdwa5-dsp:render-docs`.

## Home laptop rig

Home sessions A and B of the tuning plan (take JSON `rig laptop`, map `out1` to channel 1 and `out2` to channel
2). The bridge runs on the simulated 8x8, and `LaptopRig` plays its outputs through the notebook's sound card.
The geometry is on [`home-rig.html`](home-rig.html).

```mermaid
flowchart LR
    bridge["sdwa5-dsp bridge<br>Demo, simulated 8x8"]
    rig["LaptopRig<br>SoftwareOutputs: filters, polarity,<br>delay, gain by Chain::output(), no compressor"]
    play["Notebook sound card, playback<br>plughw:CARD=PCH,DEV=0"]
    capture["Notebook sound card, capture<br>plughw:CARD=PCH,DEV=0"]
    amp["Rotel RA-820AX"]
    left["Bose 301 left"]
    right["Bose 301 right"]
    room["Room"]
    mic["Headset mic at P1"]
    jack["Front Mic jack<br>Boost 30 dB"]
    rec["arecord<br>channel 1 analysed,<br>channel 2 the same capsule"]

    bridge -. state .-> rig
    rig -- Out1 --> play
    rig -- Out2 --> play
    play -- "channel 1, left" --> amp
    play -- "channel 2, right" --> amp
    amp -- Out1 --> left
    amp -- Out2 --> right
    left --> room
    right --> room
    room --> mic
    mic --> jack
    jack --> capture
    capture --> rec
```

## Bench rig

The measurements of 2026-09-28 and 29 ([Setup](measurements.md#setup)). Output 8 of the rack's panel has a
broken connection, so OUT6 is the reference loopback (B1).

```mermaid
flowchart LR
    bridge["sdwa5-dsp bridge<br>in ddev"]
    dsp["8x8"]
    umc["Behringer UMC1820<br>48 kHz S32_LE"]
    rec["arecord in ddev"]
    mics["Mic 1 on IN1, mic 2 on IN2<br>+48 V"]
    amps["Amplifiers"]
    speakers["Speakers"]

    bridge -. USB .-> dsp
    dsp -- "OUT7 to IN5" --> umc
    dsp -- "OUT6 to IN6, reference" --> umc
    mics --> umc
    umc --> rec
    dsp -- "speaker tests: an output" --> amps
    amps --> speakers
    speakers --> mics
```

## Inside the 8x8

The order of the processing as measured on 2026-09-29; the numbers are in
[protocol.md](protocol.md#signal-chain). The output box follows `Chain::output()`, the model, not a measured
order of its parts.

```mermaid
flowchart LR
    tone["Test tone generator"]
    input["Input"]
    gain["Input gain"]
    mute["Input mute"]
    matrix["Routing matrix"]
    chain["Output filters, delay, polarity<br>Chain::output()"]
    outgain["Output gain"]
    comp["Compressor and limiter"]
    output["Output"]

    tone --> gain
    input --> gain
    gain --> mute
    mute --> matrix
    matrix --> chain
    chain --> outgain
    outgain --> comp
    comp --> output
```

## Event rig

The patch of each event is in [`signal-chain.md`](https://github.com/SdWa5/3d/blob/main/docs/signal-chain.md)
of sdwa5-3d, and the output plan for 2026-12-19 is item 6 under [Event 2026-12-19](../TODO.md#event-2026-12-19) in `TODO.md`.
