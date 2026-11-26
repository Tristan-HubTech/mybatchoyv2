import React, { useMemo } from 'react';
import { StyleSheet, View } from 'react-native';
import { buildQrMatrix } from '../utils/qrMatrix';

export const QrCodeMatrix: React.FC<{
  value: string;
  size?: number;
}> = React.memo(({ value, size = 184 }) => {
  const matrix = useMemo(() => buildQrMatrix(value), [value]);

  if (matrix.length === 0) {
    return <View style={[styles.frame, { width: size, height: size }]} />;
  }

  const padding = 10;
  const innerSize = size - padding * 2;
  const count = matrix.length;
  const cellSize = innerSize / count;

  return (
    <View style={[styles.frame, { width: size, height: size, padding }]}>
      <View style={{ width: innerSize, height: innerSize }}>
        {matrix.map((row, rowIndex) => (
          <View key={rowIndex} style={{ flexDirection: 'row', height: cellSize }}>
            {row.map((dark, colIndex) => (
              <View
                key={colIndex}
                style={{
                  width: cellSize,
                  height: cellSize,
                  backgroundColor: dark ? '#111111' : '#FFFFFF',
                }}
              />
            ))}
          </View>
        ))}
      </View>
    </View>
  );
});

const styles = StyleSheet.create({
  frame: {
    backgroundColor: '#FFFFFF',
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
    alignSelf: 'center',
  },
});

