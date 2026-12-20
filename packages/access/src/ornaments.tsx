export function Lotus() {
  return (
    <svg
      className="lotus"
      viewBox="0 0 48 44"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <path d="M24 3C14 16 15 21 24 33C33 21 34 16 24 3Z" />
      <path d="M24 34Q10 33 9 12Q17 16 18 20M24 34Q38 33 39 12Q31 16 30 20" />
      <path d="M24 37Q8 39 2 23L12 26M24 37Q40 39 46 23L36 26M16 41H32" />
      <path d="m24 13-2 7 2 6 2-6z" fill="currentColor" stroke="none" />
    </svg>
  );
}

// A riverside skyline, drawn in a single coordinate system for the login and overview panels.
export function Riverside() {
  return (
    <svg className="river" viewBox="0 0 480 285" fill="none" aria-hidden="true">
      <defs>
        <linearGradient id="sun" x2="0" y2="1">
          <stop stopColor="#ffe8a9" />
          <stop offset="1" stopColor="#e48957" />
        </linearGradient>
        <g id="prang" stroke="#f3cd86" strokeWidth="1.4" strokeLinejoin="round">
          <path
            fill="#11534c"
            d="M-32 0v-14h5v-9h4v-14h4v-10h3l5-25 5-12 6-31 6 31 5 12 5 25h3v10h4v14h4v9h5V0"
          />
          <path d="M0-129v25m-4 9h8m-10 10H6m-14 7H8m-19 7h22m-24 9h26m-28 9h30m-34 9h38m-42 10h46m-49 11h52m-56 10h60" />
          <path d="M-13-2v-21L0-44l13 21V-2M-7-2v-19l7-11 7 11v19M0-53v-24" />
        </g>
        <g id="sala" stroke="#f9cf89" strokeWidth="1.5" strokeLinejoin="round">
          <path fill="#093f3e" d="M-38 0v-36H38V0M-56-45Q-49-28 0-80Q49-28 56-45L49-34H-49Z" />
          <path d="M0-93v15M-46-55Q-42-43 0-80Q42-43 46-55M-30-34V0M30-34V0M-23-34L0-64 23-34M-15-34V0M15-34V0M0-34V0" />
          <path d="M-26-26h7v17h-7zm52 0h-7v17h7z" fill="#ffda8d" />
        </g>
      </defs>
      <circle cx="252" cy="129" r="97" stroke="#deb570" strokeOpacity=".5" />
      <circle cx="252" cy="129" r="88" fill="url(#sun)" />
      <path d="M14 198q80-90 165-19t171-4q62-56 130-17v53H0" fill="#31786b" />
      <path d="M0 171q54-28 112 7t138 2q117-30 230-2v35H0" fill="#166057" />
      <g fill="#ffd88b">
        {[
          [74, 80],
          [124, 40],
          [379, 66],
          [416, 106],
          [336, 24],
          [146, 113],
        ].map(([x, y]) => (
          <path
            key={x}
            transform={"translate(" + x + " " + y + ")"}
            d="M0-7Q0 0 5 0Q0 0 0 7Q0 0-5 0Q0 0 0-7"
          />
        ))}
      </g>
      <use href="#sala" transform="translate(71 211) scale(.94)" />
      <use href="#prang" transform="translate(143 211) scale(.78)" />
      <use href="#prang" transform="translate(245 211) scale(1.56)" />
      <use href="#prang" transform="translate(186 211) scale(.94)" />
      <use href="#prang" transform="translate(304 211) scale(.94)" />
      <use href="#sala" transform="translate(388 211) scale(1.12)" />
      <path
        stroke="#f9d28e"
        strokeWidth="1.6"
        d="M0 211h480M44 220h86m17 0h123m67 0h107m-362 8h92m125 0h103M15 239h104m63 0h44m142 0h105M95 259h89m-58 8h138m51-1h98"
        opacity=".68"
      />
      <g fill="#efc980">
        {[96, 62, 79, 44, 66, 32, 43, 21].map((w, i) => (
          <rect key={w} x={245 - w / 2 + (i % 2) * 6} y={223 + i * 7} width={w} height="2" rx="1" />
        ))}
      </g>
      <g stroke="#ffda93" strokeWidth="2" strokeLinejoin="round">
        <path fill="#073733" d="M280 238q114 10 157-20l-18 24q-41 15-126 7z" />
        <path d="m319 239 8-17h54l10 14m-93 4-20-20m144 12 13-23" />
      </g>
    </svg>
  );
}

const paths: Record<string, string> = {
  Search: "M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0m-2 6 6 6",
  Star: "m12 2 3.1 6.3 6.9 1-5 4.9 1.2 6.8-6.2-3.3L5.8 21 7 14.2 2 9.3l6.9-1Z",
  Folder: "M3 5h7l2 2h9v13H3zM3 10h18",
  Basket: "M2 9h20l-3 12H5L2 9Zm5 0 4-6m6 6-4-6M9 13v4m6-4v4",
  Hold: "M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M10 9v6m4-6v6",
  Offline: "M3 3l18 18M9 5a16 16 0 0 1 13 3M2 8a14 14 0 0 1 4-2m-1 6a11 11 0 0 1 5-2m5 0 4 2m-11 4a6 6 0 0 1 6-1m-2 5h.1",
  Cash: "M2 5h20v14H2zM15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0M5 12h.1m13 0h.1",
  QR: "M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h3v3h4m-7 1v3m4 0h3m0-7v-1",
  Bank: "M2 9h20L12 3 2 9Zm3 3v6m7-6v6m7-6v6M2 21h20",
  Shifts: "M12 3a9 9 0 1 1-9 9 9 9 0 0 1 9-9M12 7v5l4 2",
  "Stock value": "M3 7l9-4 9 4v10l-9 4-9-4V7Zm0 0 9 4 9-4m-9 4v10M7 5l10 4",
  "Day closing": "M5 5h14v16H5zM9 3v4m6-4v4M8 13l3 3 5-5",
  Customers: "M9 12a4 4 0 1 1 0-8 4 4 0 1 1 0 8M2 21a7 7 0 0 1 14 0M19 8v6m-3-3h6",
  Balances: "M3 6h18v15H3zM4 6l13-4v4m4 5h-7v5h7",
  Profit: "M3 4v17h18M6 16l5-6 4 3 6-9m-5 0h5v5",
  Promotions: "M3 3h9l10 10-9 9L3 12zM8 8h.1",
  Labels: "M3 4v16M6 4v16M10 4v16M12 4v16M16 4v16M21 4v16",
  Suppliers:
    "M2 5h12v12H8m-4 0H2V5m12 4h5l3 5v3h-2m-4 0h-2M8 17a2 2 0 1 1-4 0 2 2 0 1 1 4 0m12 0a2 2 0 1 1-4 0 2 2 0 1 1 4 0",
  Purchases: "M3 12v9h18v-9M12 2v13m-5-5 5 5 5-5",
  Settings: "M3 6h4m4 0h10M3 18h10m4 0h4M7 6a2 2 0 1 0 4 0 2 2 0 1 0-4 0M13 18a2 2 0 1 0 4 0 2 2 0 1 0-4 0",
  Overview: "M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z",
  Products: "M3 7l9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5M12 12v10M8 5l9 5",
  "Stock history": "M3 12a9 9 0 1 0 3-7L3 8M3 3v5h5M12 7v5l4 2",
  Inventory: "M3 9h18v12H3zM2 4h20v5H2zM9 13h6",
  Stores: "M4 11v10h16V11M4 3h16l2 6a3 3 0 0 1-5 2 4 4 0 0 1-5 0 4 4 0 0 1-5 0 3 3 0 0 1-5-2zM9 21v-6h6v6",
  Staff: "M14 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0M2 21a8 7 0 0 1 16 0M17 4a4 4 0 0 1 0 8m2 3q3 1 3 6",
  Sales: "M3 3v18h18M7 16l5-6 3 3 6-8M16 5h5v5",
  Register: "M4 3h16v11H4zM9 14v3m6-3v3M3 17h18v4H3zM8 7h3",
  "My sales": "M5 2l3 2 4-2 4 2 3-2v20l-3-2-4 2-4-2-3 2zM9 9h6m-6 5h4",
  "Low stock": "M12 3 2 21h20zM12 10v4m0 3v.3",
  "Sales today": "M2 5h20v14H2zM15 12a3 3 0 1 0-6 0 3 3 0 1 0 6 0M5 9v1m14 4v1",
  "Orders today": "M4 8h16l1 13H3zM8 10V6a4 4 0 0 1 8 0v4",
  Drinks: "M4 6h13v8a6 6 0 0 1-6 6h-1a6 6 0 0 1-6-6zM17 8h2a3 3 0 0 1 0 6h-2M8 2v1m5-1v1",
  Bakery: "M5 20V11C-5 1 29 1 19 11v9zM9 9l2-3m3 4 2-3",
  Snacks: "M20 12a5 5 0 0 1-6-8A9 9 0 1 0 20 12M8 10h1m1 6h1m4-2h1",
};
export function Mark({ name }: { name: string }) {
  return (
    <svg
      className="mark"
      viewBox="0 0 24 24"
      width="18"
      height="18"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <path d={Object.hasOwn(paths, name) ? paths[name] : paths.Products} />
    </svg>
  );
}
