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
  -- los campos null que manda Psalm 6 (tags, relatedInformation) los quita el
  -- handler global de lua/stixcode/lsp/diagnostics.lua
}
