import { useRef, useState, type PointerEvent } from "react";

const W = 600;
const H = 200;

/** Draw a signature with a finger, a pen or the mouse; gives a PNG data URL, or null when empty. */
export function SignaturePad({ onChange, label, clearLabel }: { onChange: (png: string | null) => void; label: string; clearLabel: string }) {
  const canvas = useRef<HTMLCanvasElement>(null);
  const drawing = useRef(false);
  const [empty, setEmpty] = useState(true);

  const at = (e: PointerEvent) => {
    const r = canvas.current!.getBoundingClientRect();
    return [((e.clientX - r.left) * W) / r.width, ((e.clientY - r.top) * H) / r.height] as const;
  };
  const start = (e: PointerEvent) => {
    const c = canvas.current!.getContext("2d")!;
    canvas.current!.setPointerCapture(e.pointerId);
    drawing.current = true;
    c.lineWidth = 3;
    c.lineCap = c.lineJoin = "round";
    c.strokeStyle = "#13211c";
    c.beginPath();
    c.moveTo(...at(e));
  };
  const move = (e: PointerEvent) => {
    if (!drawing.current) return;
    const c = canvas.current!.getContext("2d")!;
    c.lineTo(...at(e));
    c.stroke();
    if (empty) setEmpty(false);
  };
  const stop = () => {
    if (!drawing.current) return;
    drawing.current = false;
    if (!empty) onChange(canvas.current!.toDataURL("image/png"));
  };
  const clear = () => {
    canvas.current!.getContext("2d")!.clearRect(0, 0, W, H);
    setEmpty(true);
    onChange(null);
  };

  return (
    <div>
      <canvas ref={canvas} width={W} height={H} role="img" aria-label={label}
        onPointerDown={start} onPointerMove={move} onPointerUp={stop} onPointerCancel={stop}
        style={{ width: "100%", aspectRatio: `${W} / ${H}`, border: "1px dashed #b9c7c0", borderRadius: 8, background: "#fff", touchAction: "none", cursor: "crosshair", display: "block" }} />
      {!empty && <button type="button" onClick={clear} style={{ background: "none", border: "none", padding: "6px 0", color: "#0e7c5a", fontSize: 13, cursor: "pointer" }}>{clearLabel}</button>}
    </div>
  );
}
