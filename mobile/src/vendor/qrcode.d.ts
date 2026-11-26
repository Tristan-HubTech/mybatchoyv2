interface QrCodeMatrixInstance {
  addData(data: string, mode?: 'Numeric' | 'Alphanumeric' | 'Byte' | 'Kanji'): void;
  make(): void;
  getModuleCount(): number;
  isDark(row: number, col: number): boolean;
}

declare function qrcode(
  typeNumber: number,
  errorCorrectionLevel: 'L' | 'M' | 'Q' | 'H'
): QrCodeMatrixInstance;

declare namespace qrcode {
  const stringToBytesFuncs: Record<string, (s: string) => number[]>;
  let stringToBytes: (s: string) => number[];
}

export = qrcode;

