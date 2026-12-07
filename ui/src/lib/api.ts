/** 与 PHP 接口交互的薄封装：统一取 CSRF、拼 FormData、解析 JSON 错误。 */

export function csrfToken(): string {
  const meta = document.querySelector('meta[name="csrf-token"]')
  return meta?.getAttribute("content") || ""
}

type Fields = Record<string, string | File[] | undefined>

/** POST 到同目录的 action.php（op + csrf_token + 业务字段）。失败抛出服务端原文。 */
export async function postOp<T = unknown>(op: string, fields: Fields = {}): Promise<T> {
  const form = new FormData()
  form.append("op", op)
  form.append("csrf_token", csrfToken())

  for (const [key, value] of Object.entries(fields)) {
    if (value === undefined) continue
    if (Array.isArray(value)) {
      for (const file of value) form.append(key, file)
    } else {
      form.append(key, value)
    }
  }

  const res = await fetch("action.php", {
    method: "POST",
    body: form,
    credentials: "same-origin",
    headers: { "X-Requested-With": "fetch" },
  })

  const json = (await res.json().catch(() => null)) as
    | { ok: boolean; msg?: string; data?: T }
    | null

  if (!json || !json.ok) {
    throw new Error((json && json.msg) || "请求失败，请稍后重试")
  }
  return (json.data ?? ({} as T)) as T
}
