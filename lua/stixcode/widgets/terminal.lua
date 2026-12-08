local mapper = require("common.mapper").map

require("toggleterm").setup({
  size = function (term)
    if term.direction == "horizontal" then
      return 15
    elseif term.direction == "vertical" then
      return vim.o.columns * 0.4
    end
  end,
})

mapper({ 'n', 't' }, '<Leader>b', '<cmd>ToggleTerm direction=horizontal<CR>', 'Toggle terminal abajo')
mapper({ 'n', 't' }, '<Leader>B', '<cmd>2ToggleTerm direction=vertical<CR>', 'Toggle terminal derecha')
