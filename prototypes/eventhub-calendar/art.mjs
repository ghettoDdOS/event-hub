import { writeFileSync } from "node:fs";
import { crc32, deflateSync } from "node:zlib";

// Two crops of the same technical print: offset tracks resolve into one dense plate.
const cobalt = {
  ground: [36, 61, 201],
  dark: [25, 43, 152],
  frame: [119, 146, 255],
  bright: [211, 223, 255],
  white: [250, 252, 255],
};
const palettes = {
  cobalt,
  signal: {
    ground: [255, 133, 61],
    dark: [116, 46, 17],
    frame: [255, 210, 171],
    bright: [255, 239, 225],
    white: [255, 255, 255],
  },
  print: {
    ground: [199, 30, 46],
    dark: [111, 18, 31],
    frame: [255, 173, 180],
    bright: [255, 227, 229],
    white: [255, 255, 255],
  },
  night: {
    ground: [35, 34, 36],
    dark: [13, 13, 15],
    frame: [255, 165, 125],
    bright: [255, 223, 207],
    white: [255, 247, 240],
  },
};
const clamp = (n) => Math.max(0, Math.min(n, 1));
const mod = (n, period) => ((n % period) + period) % period;

function steer(x, y, cx, cy, angle, width, height, corner) {
  const u = (x - cx) * Math.cos(angle) - (y - cy) * Math.sin(angle);
  const v = (x - cx) * Math.sin(angle) + (y - cy) * Math.cos(angle);
  const a = Math.abs(u) - width + corner;
  const b = Math.abs(v) - height + corner;
  return Math.hypot(Math.max(0, a), Math.max(0, b)) + Math.min(0, Math.max(a, b)) - corner;
}

function print(name, detail, palette, scale = 1) {
  const inks = palettes[palette];
  const width = 1360 * scale;
  const height = 560 * scale;
  const stride = width * 3 + 1;
  const pixels = Buffer.alloc(stride * height);
  for (let row = 0; row < height; row++) {
    pixels[row * stride] = 1;
    const previous = [0, 0, 0];
    const y = row / scale;
    for (let column = 0; column < width; column++) {
      const x = column / scale;
      let rgb = inks.ground;
      function lay(ink, opacity) {
        if (opacity > 0) rgb = rgb.map((channel, i) => channel + (ink[i] - channel) * opacity);
      }

      const active = clamp((x - 65) / 475);
      const dx = mod(x + 4, 22) - 11;
      const dy = mod(y + 5, 22) - 11;
      lay(inks.frame, active * 0.58 * clamp(2.05 - Math.hypot(dx, dy)));

      const d = steer(
        x,
        y,
        detail ? 975 : 1000,
        detail ? 185 : 260,
        detail ? -0.65 : 0.55,
        380,
        189,
        137,
      );
      const track = Math.abs(mod(d + 12, 24) - 12);
      const envelope = clamp(1 - Math.max(d - 88, -d - 154, 0) / 18);
      lay(inks.dark, active * envelope * 0.72 * clamp(1.4 - Math.abs(mod(d + 4, 24) - 12)));
      lay(inks.frame, active * envelope * clamp(2.4 - track));
      lay(inks.bright, active * envelope * clamp(1.05 - track) * 0.88);

      const plate = steer(
        x,
        y,
        detail ? 1145 : 1260,
        detail ? 322 : 142,
        detail ? 0.43 : -0.35,
        148,
        87,
        24,
      );
      const plateTracks = Math.abs(mod(plate + 9, 18) - 9);
      lay(inks.dark, clamp(-plate + 0.5) * 0.87);
      lay(inks.white, (plate < 1 ? 1 : 0) * clamp(1.4 - plateTracks) * 0.62);
      lay(inks.white, clamp(2.2 - Math.abs(plate)) * 0.88);

      const register =
        (Math.abs(x - 574) < 2 && Math.abs(y - 102) < 13) ||
        (Math.abs(y - 102) < 2 && Math.abs(x - 574) < 13);
      if (register) lay(inks.bright, 0.9);
      if (y === 492 && x > 481) lay(inks.frame, 0.66);
      if (y >= 480 && y <= 504 && x > 481 && mod(x, 48) <= 1) lay(inks.bright, 0.8);

      const offset = row * stride + column * 3 + 1;
      for (let channel = 0; channel < 3; channel++) {
        const value = Math.round(rgb[channel]);
        pixels[offset + channel] = value - previous[channel];
        previous[channel] = value;
      }
    }
  }
  const int = (n) => {
    const bytes = Buffer.alloc(4);
    bytes.writeUInt32BE(n);
    return bytes;
  };
  const chunk = (type, data) => {
    const body = Buffer.concat([Buffer.from(type), data]);
    return Buffer.concat([int(data.length), body, int(crc32(body))]);
  };
  writeFileSync(
    new URL(`./public/${name}.png`, import.meta.url),
    Buffer.concat([
      Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]),
      chunk("IHDR", Buffer.concat([int(width), int(height), Buffer.from([8, 2, 0, 0, 0])])),
      chunk("IDAT", deflateSync(pixels, { level: 9 })),
      chunk("IEND", Buffer.alloc(0)),
    ]),
  );
}

for (const palette of Object.keys(palettes)) {
  const prefix = palette === "cobalt" ? "circuit" : palette;
  print(prefix, false, palette);
  print(`${prefix}-detail`, true, palette);
  print(`${prefix}-mobile`, false, palette, 0.5);
  print(`${prefix}-detail-mobile`, true, palette, 0.5);
}
