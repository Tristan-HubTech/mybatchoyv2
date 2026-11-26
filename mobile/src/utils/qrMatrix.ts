import qrcode from '../vendor/qrcode.js';

/**
 * Generate a 2D boolean QR matrix from a provisioning URI without DOM or native SVG dependencies.
 */
export function buildQrMatrix(text: string): boolean[][] {
  const value = (text || '').trim();
  if (!value) {
    return [];
  }

  if (qrcode.stringToBytesFuncs && qrcode.stringToBytesFuncs['UTF-8']) {
    qrcode.stringToBytes = qrcode.stringToBytesFuncs['UTF-8'];
  }

  const qr = qrcode(0, 'M');
  qr.addData(value, 'Byte');
  qr.make();

  const count = qr.getModuleCount();
  const matrix: boolean[][] = [];
  for (let r = 0; r < count; r += 1) {
    const row: boolean[] = [];
    for (let c = 0; c < count; c += 1) {
      row.push(Boolean(qr.isDark(r, c)));
    }
    matrix.push(row);
  }

  return matrix;
}

