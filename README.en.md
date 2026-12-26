# Samsung Tizen for IP-Symcon

[Deutsche Version](README.md)

Controls Samsung TVs running Tizen: **power and input, switchable and with feedback**, plus volume and mute.

This repository is a fork of [Acer90/SamsungTizen](https://github.com/Acer90/SamsungTizen) (Swen Babenschneider). The module was largely rewritten for version 2.x and follows the approach of the Homebridge plugin [homebridge-samsung-tizen](https://github.com/tavicu/homebridge-samsung-tizen).

| Function | Path | Feedback |
|---|---|---|
| Power | local | immediately via SSDP, otherwise every 10 s |
| Volume, mute | local (UPnP) | every 30 s |
| Input (HDMI 1–4, TV) | SmartThings cloud | immediately when switched from Symcon, otherwise every 30 s |

## Please read first

- **A replacement, not an add-on.** The module uses the same GUIDs as "Samsung Tizen" from the Module Store and cannot be installed alongside it.
- **Input needs a SmartThings token.** Tokens created since 30 December 2024 are valid for 24 hours only, so the input works permanently only with an older token, and only as long as Samsung keeps accepting those (sources: [SmartThings documentation](https://developer.smartthings.com/docs/getting-started/authorization-and-permissions), [announcement on old tokens](https://community.smartthings.com/t/update-on-long-lived-personal-access-tokens-pats-expiration-delayed-new-features-coming/314618)). **So do not delete an old token**, it cannot be replaced. Power, volume and mute do not need SmartThings.
- **Tested** so far with two TVs only, on Symcon 9.1 (Docker).
- **Removed** compared to the original: starting and listing apps, opening a web page, channel selection.

## Requirements

- IP-Symcon 8.0 or later
- Samsung TV running Tizen (2016 or later) in the same network as Symcon
- a fixed IP address for the TV
- Symcon in Docker: host networking, so that SSDP and Wake-on-LAN get through

## Installation

1. **Back up Symcon.**
2. If "Samsung Tizen" from the Module Store is installed, remove it first.
3. Add this address in the core instance "Modules" (Module Control):
   `https://github.com/roe1974/Symcon-SamsungTizen`
4. If Symcon asks whether to replace the module with the one from the Module Store: **always answer "No".** "Yes" removes this module and installs the original. To turn the question off, open the advanced settings in "Modules" and untick the store transfer check for this module.
5. Create a "SamsungTizen" instance. The module creates the required Multicast Socket itself.

New versions are available in "Modules" via the check for updates.

## Setup

You need these values:

| Value | Needed for | Where to find it |
|---|---|---|
| **IP address** | always | network status on the TV or in your router. Assign it permanently in the router |
| **MAC address** | switching on | network status on the TV or in your router, format `AA:BB:CC:DD:EE:FF`. LAN and Wi-Fi have different addresses: use the one of the active connection |
| **Device ID** (`deviceId`) | input only | [my.smartthings.com/advanced](https://my.smartthings.com/advanced) → Devices → your TV. The TV must be registered in the SmartThings app first |
| **SmartThings token** | input only | [account.smartthings.com/tokens](https://account.smartthings.com/tokens), with read and execute permissions for devices. New tokens are valid for 24 hours only, see above |

Power, volume and mute work without device ID and token. Leave both fields empty in that case.

If you use homebridge-samsung-tizen, all four values are in its `config.json`: `ip`, `mac`, `deviceId` and `apiKey`.

1. Enter IP and MAC address, for the input also device ID and token.
2. Optionally name the inputs, e.g. "Apple TV". The names appear in the variable "Input".
3. If the sound goes through a soundbar or an amplifier, tick **"Sound via soundbar or amplifier"** (see below).
4. Tick "Active" and apply.
5. Test "Switch off" or "Switch on" in the instance. On the first key command the TV asks for permission, confirm with the remote control.

Some button messages in the instance are in German only.

**Never publish your SmartThings token**, not even in screenshots or bug reports.

### Soundbar or amplifier

If the sound does not come from the TV, e.g. with a soundbar on HDMI ARC/eARC, the remote control changes the soundbar's volume. The TV then only reports its own value, which is wrong. With this option "Volume" and "Mute" are left out and no longer polled.

**Note:** Existing "Volume" and "Mute" variables are deleted. If you untick the option again, they are created with new IDs.

## Variables

| Name | Type | |
|---|---|---|
| Power | Boolean | shows and switches power |
| Input | Integer | 0 = off, unknown or TV app · 8–11 = HDMI 1–4 · 14 = TV |
| Volume | Integer | 0–100, not with a soundbar |
| Mute | Boolean | off when the TV is off, not with a soundbar |

Switch with `RequestAction($VariableID, $Value)`. The PHP functions are listed in the [German README](README.md#php-befehle).

## Upgrading from the original

- Module GUID, prefix and idents are unchanged.
- "Status", "Input", "Volume" and "Mute" are kept with their IDs. "Status" keeps its name, in new instances the variable is called **"Power"**. You can rename it at any time.
- **"Starten" is deleted automatically**, power is now switched via "Power" or "Status". Adapt scripts and visualisations first.
- "Token", "Apps", "RunningApp" and "Channel" are no longer used and can be deleted with a button in the instance.

## License

[GNU General Public License v3.0](LICENSE), like the original. Not affiliated with Samsung or Symcon.
