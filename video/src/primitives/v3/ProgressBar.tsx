import React from 'react';

export type ProgressBarProps = {
  /** 0 to 1 through the whole cut. */
  progress: number;
  /** Where each chapter after the first begins, 0 to 1. */
  ticks: number[];
  color: string;
  width: number;
};

const HEIGHT = 4;

/** A hairline along the bottom edge that fills as the cut plays, notched where each chapter starts. */
export const ProgressBar: React.FC<ProgressBarProps> = ({ progress, ticks, color, width }) => (
  <div
    data-testid="progress-bar"
    style={{ position: 'absolute', left: 0, bottom: 0, width, height: HEIGHT, background: 'rgba(0,0,0,0.14)' }}
  >
    <div style={{ width: width * progress, height: HEIGHT, background: color }} />
    {ticks.map((tick) => (
      <div
        key={tick}
        style={{ position: 'absolute', left: width * tick - 1, top: 0, width: 2, height: HEIGHT, background: 'rgba(255,255,255,0.85)' }}
      />
    ))}
  </div>
);
