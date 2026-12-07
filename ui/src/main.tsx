import { createRoot } from "react-dom/client"
import "./index.css"
import "./island.css"
import { TicketSheet } from "./fabric-sheet"
import { CardCreate } from "./card-create"
import { CardListControls } from "./card-list-controls"

// 每个挂载点独立成岛：缺哪个就跳过，不影响另一个。
const sheetHost = document.getElementById("fabric-ui-root")
if (sheetHost) {
  createRoot(sheetHost).render(<TicketSheet />)
}

const cardsHost = document.getElementById("fabric-cards-root")
if (cardsHost) {
  createRoot(cardsHost).render(<CardCreate />)
}

const controlsHost = document.getElementById("fabric-cards-controls")
if (controlsHost) {
  createRoot(controlsHost).render(<CardListControls />)
}
