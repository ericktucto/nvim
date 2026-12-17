-- Algunos servidores LSP (p. ej. Psalm 6) mandan como `null` los campos
-- opcionales de un diagnóstico ("tags": null, "relatedInformation": null). En
-- Lua llegan como vim.NIL, que es userdata y no nil, y Neovim 0.12 los trata
-- como presentes:
--   tags               → falla al recibir el diagnóstico (tags_lsp_to_vim)
--   relatedInformation → falla vim.diagnostic.open_float (el float del CursorHold)
-- con "bad argument #1 to 'ipairs' (table expected, got userdata)".
-- Aquí se quitan esos campos antes de que Neovim guarde los diagnósticos.

local function strip_nulls(diagnostics)
  if type(diagnostics) ~= "table" then
    return
  end

  for _, diagnostic in ipairs(diagnostics) do
    for key, value in pairs(diagnostic) do
      if value == vim.NIL then
        diagnostic[key] = nil
      end
    end
  end
end

-- push: el servidor manda los diagnósticos (p. ej. Psalm)
local publish = vim.lsp.handlers["textDocument/publishDiagnostics"]
vim.lsp.handlers["textDocument/publishDiagnostics"] = function (err, result, ctx, config)
  if type(result) == "table" then
    strip_nulls(result.diagnostics)
  end

  return publish(err, result, ctx, config)
end

-- pull: Neovim los pide (p. ej. phpantom)
local pull = vim.lsp.handlers["textDocument/diagnostic"]
vim.lsp.handlers["textDocument/diagnostic"] = function (err, result, ctx, config)
  if type(result) == "table" then
    strip_nulls(result.items)
  end

  return pull(err, result, ctx, config)
end
