# Pinout — ESP32 WROOM DevKit V1 (single meter)

Applies to `firmware/esp32.WROOM.DevKit.V1_ds1307_ac_energy_meter/`,
**FW 2.2.0 and later**, on the grouped-module PCB
(`hardware/esp32_module_grouped*.dip`). Never use GPIO 6..11 (SPI flash).

Full circuit with every resistor and capacitor (recommended value and
acceptable min–max): [`schematic_wroom.svg`](schematic_wroom.svg), or for printing
[`schematic_wroom.pdf`](schematic_wroom.pdf) (A4 landscape: overview + 4 enlarged sections).
The same parts as a list: [`rc_list_wroom.xlsx`](rc_list_wroom.xlsx) (Excel) and
[`rc_list_wroom.pdf`](rc_list_wroom.pdf) (printable).

> **Silkscreen error on this PCB:** the labels **32** and **35** are swapped.
> The pad printed **"35"** (pad 13) is really **GPIO32**, and the pad printed
> **"32"** (pad 12) is really **GPIO35**, which is input-only. Never route an
> output to the pad printed "32". The firmware always uses the real GPIO.

| Peripheral pin | Real GPIO | Pad | Silkscreen | Notes |
|---|---|---|---|---|
| **PZEM-004T v3.0** | | | | UART2 (`Serial2`) |
| TX (→ ESP32 RX2) | GPIO16 | 20 | 16 | |
| RX (← ESP32 TX2) | GPIO17 | 22 | 17 | |
| **DS1307 RTC (I²C)** | | | | 100 kHz; pull-ups to 3.3 V |
| SDA | GPIO13 | 18 | 13 | |
| SCL | GPIO32 | 13 | **35** (mislabelled) | |
| **CR2032 coin-cell sense** | GPIO34 | 11 | 34 | input-only ADC1_CH6; full cell voltage at the pin (~3 V), `COINCELL_DIVIDER_RATIO 1.0` (FW 2.5.2+) |
| **Status LED (external)** | GPIO33 | 14 | 33 | GPIO33 → resistor (~330 Ω) → LED → GND, active-high |
| **AC-cutoff relay** (PC817 input) | GPIO25 | 15 | 25 | GPIO25 → 330 Ω → PC817 anode, cathode → GND, 12 kΩ GPIO25 → GND. Active-high: HIGH = energize = cut AC (`RELAY_ACTIVE_HIGH 1`); held off at boot by the pull-down |
| BOOT button | GPIO0 | — | on-board | strapping pin, read only after boot |

Older boards use different pins and are not compatible with FW 2.2.0 — keep
them on their own firmware or rewire them:

| FW | SDA | SCL | LED | Relay | Coin-cell |
|---|---|---|---|---|---|
| ≤ 2.0.0 | 4 | 15 | 2 | 26 | 35 (no divider) |
| 2.1.0 | 32 | 33 | 26 | 13 | 39 |

If the reported `coincell_mv` is off by a fixed factor, set
`COINCELL_DIVIDER_RATIO` in `config.h` to (R_top + R_bottom) / R_bottom for the
board's actual resistors.

## Relay / AC-cutoff wiring

- The relay is an **off-hours AC cutoff**. Wire the AC feed through the
  contactor's **NC (normally-closed)** contacts so that **de-energized = AC
  powered**. GPIO25 energizes the coil only to *cut* the AC during off hours; a
  dead controller leaves the AC running (fail-safe).
- Use a **contactor rated for the compressor's locked-rotor inrush** (1.5–2 ton
  AC), not a small PCB relay, and drive its coil via the module's isolated
  input.
- The PZEM must be powered **independently of the cut circuit** (its measured
  branch reads ~0 after a cut — the firmware latches through that; it must not
  lose its own supply).

## Power and ground

- The PZEM logic side and the DS1307 run from **5 V**, not 3.3 V.
- ESP32 GPIOs are **not** 5 V tolerant. Many DS1307 breakout boards pull SDA/SCL
  up to 5 V: remove those pull-ups and use 4.7 kΩ to 3.3 V instead.
- **Common ground is mandatory**: PZEM 5 V GND, DS1307 GND, relay GND and ESP32
  GND must share a single rail. Without it, UART and I²C traffic is unreliable.
