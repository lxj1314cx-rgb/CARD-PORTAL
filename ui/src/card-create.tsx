import { useState } from "react"
import { Popover } from "@/components/fabricui/popover"
import { Button } from "@/components/fabricui/button"
import { Field, FieldHint, FieldLabel, Input } from "@/components/fabricui/input"
import { postOp } from "@/lib/api"

type CreateResult = { codes: string[] }

/**
 * 卡密批量签发：Fabric Kit Popover。
 * 生成成功后把明文抛给页面（admin.js 负责展示与刷新列表），明文只出现这一次。
 */
export function CardCreate() {
  const [open, setOpen] = useState(false)
  const [count, setCount] = useState("1")
  const [note, setNote] = useState("")
  const [error, setError] = useState("")
  const [saving, setSaving] = useState(false)

  const submit = async () => {
    if (saving) return
    const n = Number(count)
    if (!Number.isFinite(n) || n < 1 || n > 100) {
      setError("数量需为 1–100 的整数")
      return
    }

    setSaving(true)
    setError("")
    try {
      const data = await postOp<CreateResult>("cards_create", {
        count: String(Math.trunc(n)),
        note: note.trim(),
      })
      window.dispatchEvent(
        new CustomEvent("fk:cards-created", { detail: { codes: data.codes || [] } }),
      )
      setCount("1")
      setNote("")
      setOpen(false)
    } catch (err) {
      setError(err instanceof Error ? err.message : "生成失败，请稍后重试")
    } finally {
      setSaving(false)
    }
  }

  return (
    <Popover
      className="cards-pop"
      label="批量签发卡密"
      open={open}
      onOpenChange={(next) => {
        setOpen(next)
        if (next) setError("")
      }}
      bar={
        <>
          <span className="file__icon" aria-hidden="true">
            <svg className="icon" viewBox="0 0 24 24">
              <path d="M12 5v14" />
              <path d="M5 12h14" />
            </svg>
          </span>
          <span className="file__text">
            <span className="file__name">批量签发卡密</span>
            <span className="file__meta">明文仅显示一次</span>
          </span>
        </>
      }
      trigger={saving ? "生成中…" : "生成"}
    >
      <div className="cards-pop__form">
        <Field as="div">
          <FieldLabel htmlFor="fk-card-count">数量</FieldLabel>
          <Input
            id="fk-card-count"
            type="number"
            min={1}
            max={100}
            inputMode="numeric"
            value={count}
            onChange={(e) => setCount(e.target.value)}
          />
          <FieldHint>1–100 张，生成后请立即保存。</FieldHint>
        </Field>

        <Field as="div">
          <FieldLabel htmlFor="fk-card-note">备注</FieldLabel>
          <Input
            id="fk-card-note"
            type="text"
            maxLength={60}
            placeholder="例如：客户A"
            value={note}
            onChange={(e) => setNote(e.target.value)}
          />
        </Field>

        {error && (
          <p className="cards-pop__error" role="alert">
            {error}
          </p>
        )}

        <Button variant="primary" className="cards-pop__submit" onClick={submit} disabled={saving}>
          {saving ? "生成中…" : "确认生成"}
        </Button>
      </div>
    </Popover>
  )
}
