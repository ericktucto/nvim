-- Psalm como LSP: solo arranca en proyectos con psalm.xml (o psalm.xml.dist) y
-- usa el psalm de vendor/bin de ese proyecto (o uno global si no tiene).
-- En cada proyecto: composer require --dev vimeo/psalm && vendor/bin/psalm --init

---@type vim.lsp.Config
return {
  -- el binario se busca en la raíz del proyecto del archivo, no en el cwd
  -- (así funciona aunque abras nvim desde otra carpeta)
  cmd = function (dispatchers, config)
    local root = config.root_dir
    local bin = 'psalm'
    if root and vim.fn.executable(root .. '/vendor/bin/psalm') == 1 then
      bin = root .. '/vendor/bin/psalm'
    end
    return vim.lsp.rpc.start({ bin, '--language-server' }, dispatchers, { cwd = root })
  end,
  filetypes = { 'php' },
  root_markers = { 'psalm.xml', 'psalm.xml.dist' },
  -- sin psalm.xml no arranca (si no, psalm fallaría en cada proyecto PHP)
  workspace_required = true,
  handlers = {
    ["textDocument/publishDiagnostics"] = function (err, result, ctx, config)
      if result and result.diagnostics then
        for _, diagnostic in ipairs(result.diagnostics) do
          -- Psalm suele enviar tags como userdata/null en 0.12
          if diagnostic.tags and type(diagnostic.tags) ~= "table" then
            diagnostic.tags = {}
          end
        end
      end
      vim.lsp.diagnostic.on_publish_diagnostics(err, result, ctx, config)
    end,
  },
}
