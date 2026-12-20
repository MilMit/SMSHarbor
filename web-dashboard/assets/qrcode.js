/* Minimal Pure-JS QR Code SVG Generator (Model 2, Byte mode, ECC Level L, Versions 1..6) */
(function (global) {
  'use strict';

  var VERSIONS = [
    null,
    { size: 21, total: 26, data: 19, ecc: 7, align: [] },
    { size: 25, total: 44, data: 34, ecc: 10, align: [6, 18] },
    { size: 29, total: 70, data: 55, ecc: 15, align: [6, 22] },
    { size: 33, total: 100, data: 80, ecc: 20, align: [6, 26] },
    { size: 37, total: 134, data: 108, ecc: 26, align: [6, 30] },
    { size: 41, total: 172, data: 136, ecc: 36, align: [6, 34] }
  ];

  var EXP = new Array(256), LOG = new Array(256);
  (function () {
    var x = 1;
    for (var i = 0; i < 255; i++) {
      EXP[i] = x;
      LOG[x] = i;
      x = (x << 1) ^ (x & 0x80 ? 0x11d : 0);
    }
    EXP[255] = EXP[0];
  })();

  function gfMul(a, b) {
    return (a === 0 || b === 0) ? 0 : EXP[(LOG[a] + LOG[b]) % 255];
  }

  function rsGenPoly(deg) {
    var poly = [1];
    for (var i = 0; i < deg; i++) {
      var next = new Array(poly.length + 1).fill(0);
      var f = EXP[i];
      for (var j = 0; j < poly.length; j++) {
        next[j] ^= poly[j];
        next[j + 1] ^= gfMul(poly[j], f);
      }
      poly = next;
    }
    return poly;
  }

  function rsEncode(data, eccLen) {
    var gen = rsGenPoly(eccLen);
    var res = data.slice().concat(new Array(eccLen).fill(0));
    for (var i = 0; i < data.length; i++) {
      var coef = res[i];
      if (coef !== 0) {
        for (var j = 0; j < gen.length; j++) {
          res[i + j] ^= gfMul(gen[j], coef);
        }
      }
    }
    return res.slice(data.length);
  }

  function toUtf8Bytes(str) {
    if (typeof TextEncoder !== 'undefined') return Array.from(new TextEncoder().encode(str));
    var out = [];
    for (var i = 0; i < str.length; i++) {
      var c = str.charCodeAt(i);
      if (c < 128) out.push(c);
      else if (c < 2048) out.push(192 | (c >> 6), 128 | (c & 63));
      else out.push(224 | (c >> 12), 128 | ((c >> 6) & 63), 128 | (c & 63));
    }
    return out;
  }

  function encodeMatrix(text) {
    var bytes = toUtf8Bytes(String(text || ''));
    var ver = 1;
    while (ver < VERSIONS.length && bytes.length + 3 > VERSIONS[ver].data) ver++;
    if (ver >= VERSIONS.length) ver = VERSIONS.length - 1;
    var spec = VERSIONS[ver];
    var maxBytes = spec.data - 2;
    if (bytes.length > maxBytes) bytes = bytes.slice(0, maxBytes);

    var bits = [];
    function pushBits(val, len) {
      for (var i = len - 1; i >= 0; i--) bits.push((val >> i) & 1);
    }
    pushBits(4, 4); // Byte mode
    pushBits(bytes.length, 8);
    for (var i = 0; i < bytes.length; i++) pushBits(bytes[i], 8);
    pushBits(0, Math.min(4, spec.data * 8 - bits.length));
    while (bits.length % 8 !== 0) bits.push(0);

    var cw = [];
    for (var b = 0; b < bits.length; b += 8) {
      var v = 0;
      for (var k = 0; k < 8; k++) v = (v << 1) | bits[b + k];
      cw.push(v);
    }
    var pads = [0xec, 0x11], pi = 0;
    while (cw.length < spec.data) cw.push(pads[pi++ % 2]);
    var full = cw.concat(rsEncode(cw, spec.ecc));

    var n = spec.size;
    var mat = Array.from({ length: n }, function () { return new Array(n).fill(-1); });
    var res = Array.from({ length: n }, function () { return new Array(n).fill(false); });

    function setMod(r, c, val, reserved) {
      if (r >= 0 && r < n && c >= 0 && c < n) {
        mat[r][c] = val ? 1 : 0;
        if (reserved) res[r][c] = true;
      }
    }

    function placeFinder(r0, c0) {
      for (var dr = -1; dr <= 7; dr++) {
        for (var dc = -1; dc <= 7; dc++) {
          var inBox = dr >= 0 && dr <= 6 && dc >= 0 && dc <= 6;
          var onBorder = dr === 0 || dr === 6 || dc === 0 || dc === 6;
          var inCenter = dr >= 2 && dr <= 4 && dc >= 2 && dc <= 4;
          setMod(r0 + dr, c0 + dc, inBox && (onBorder || inCenter), true);
        }
      }
    }
    placeFinder(0, 0);
    placeFinder(0, n - 7);
    placeFinder(n - 7, 0);

    for (var t = 8; t < n - 8; t++) {
      setMod(6, t, t % 2 === 0, true);
      setMod(t, 6, t % 2 === 0, true);
    }

    if (spec.align.length >= 2) {
      var ac = spec.align[1];
      for (var ar = -2; ar <= 2; ar++) {
        for (var aco = -2; aco <= 2; aco++) {
          setMod(ac + ar, ac + aco, Math.abs(ar) === 2 || Math.abs(aco) === 2 || (ar === 0 && aco === 0), true);
        }
      }
    }

    setMod(n - 8, 8, 1, true); // Dark module
    for (var f = 0; f < 9; f++) {
      if (f !== 6) { res[8][f] = true; res[f][8] = true; }
    }
    for (var f2 = 0; f2 < 8; f2++) {
      res[8][n - 1 - f2] = true;
      res[n - 1 - f2][8] = true;
    }

    var allBits = [];
    for (var ci = 0; ci < full.length; ci++) {
      for (var bi = 7; bi >= 0; bi--) allBits.push((full[ci] >> bi) & 1);
    }
    var idx = 0, dir = -1;
    for (var col = n - 1; col > 0; col -= 2) {
      if (col === 6) col--;
      for (var step = 0; step < n; step++) {
        var row = dir === -1 ? (n - 1 - step) : step;
        for (var d = 0; d < 2; d++) {
          var cc = col - d;
          if (!res[row][cc]) {
            var bit = idx < allBits.length ? allBits[idx++] : 0;
            if ((row + cc) % 2 === 0) bit ^= 1; // Mask 0
            mat[row][cc] = bit;
          }
        }
      }
      dir = -dir;
    }

    // Format info for ECC Level L (01) + Mask 0 (000) -> 0x77C4 (15 bits)
    var fmt = 0x77c4;
    for (var i2 = 0; i2 < 15; i2++) {
      var b2 = (fmt >> (14 - i2)) & 1;
      if (i2 < 6) mat[i2][8] = b2;
      else if (i2 < 8) mat[i2 + 1][8] = b2;
      else mat[n - 15 + i2][8] = b2;
      if (i2 < 8) mat[8][n - 1 - i2] = b2;
      else if (i2 < 9) mat[8][15 - i2] = b2;
      else mat[8][14 - i2] = b2;
    }
    return mat;
  }

  global.renderQrSvg = function (text, sizePx) {
    var mat = encodeMatrix(text);
    var n = mat.length;
    var px = sizePx || 160;
    var cells = '';
    for (var r = 0; r < n; r++) {
      for (var c = 0; c < n; c++) {
        if (mat[r][c] === 1) {
          cells += '<rect x="' + (c + 2) + '" y="' + (r + 2) + '" width="1" height="1" fill="#0F172A"/>';
        }
      }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + (n + 4) + ' ' + (n + 4) + '" width="' + px + '" height="' + px + '" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#FFFFFF"/>' + cells + '</svg>';
  };
})(window);
